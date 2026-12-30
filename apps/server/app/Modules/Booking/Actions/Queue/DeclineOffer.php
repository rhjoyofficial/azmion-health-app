<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Queue;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Enums\QueueStatus;
use App\Modules\Booking\Jobs\TickInstantQueueJob;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\OwnOffer;
use App\Modules\Booking\Support\PatientLine;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The duty doctor says no: this doctor is not asked again for this patient, and the next one is asked at once. The doctor stays there
 * for the next patient. Every no is written into the audit log: whoever picks patients is seen (plan-WP-12, threat T9).
 */
final class DeclineOffer
{
    public function __construct(private readonly OwnOffer $offers, private readonly AuditLogger $audit, private readonly Clock $clock) {}

    /**
     * @throws BookingProblem offer_expired (409)
     * @throws NotFoundHttpException it never was an offer to this doctor's shift
     * @throws AuthorizationException the login may not answer offers
     */
    public function handle(User $user, string $entryId): void
    {
        Gate::forUser($user)->authorize(BookingPermissions::OFFER_ANSWER);
        [$doctorId, $seen] = $this->offers->open($user, $entryId);

        DB::transaction(function () use ($doctorId, $seen): void {
            // The old state stands in the WHERE: the end of the seconds, a patient who left and the own yes have changed it.
            $changed = DB::update(<<<'SQL'
                UPDATE queue_entries SET status = 'waiting', offered_doctor_id = NULL, offer_expires_at = NULL, offered_by = NULL, updated_at = ?::timestamptz,
                       declined_doctor_ids = CASE WHEN ?::uuid = ANY (declined_doctor_ids) THEN declined_doctor_ids ELSE array_append(declined_doctor_ids, ?::uuid) END
                 WHERE id = ? AND status = 'offered' AND offered_doctor_id = ?::uuid
                SQL, [PatientLine::text($this->clock->now()), $doctorId, $doctorId, $seen->id, $doctorId]);
            if ($changed === 0) {
                // A second press on a no that was taken says nothing.
                $entry = QueueEntry::query()->findOrFail($seen->id);
                if ($entry->assigned_doctor_id !== $doctorId && in_array($doctorId, $entry->declined_doctor_ids, true)) {
                    return;
                }
                throw new BookingProblem('offer_expired');
            }
            $this->audit->audit('queue.offer_declined', $seen, ['status' => QueueStatus::Offered->value, 'offered_doctor_id' => $doctorId],
                ['status' => QueueStatus::Waiting->value, 'declined_by_doctor_id' => $doctorId]);
            PatientLine::offerGone($doctorId, $seen->id);
            DB::afterCommit(static fn () => TickInstantQueueJob::dispatch());
        }, 3);
    }
}
