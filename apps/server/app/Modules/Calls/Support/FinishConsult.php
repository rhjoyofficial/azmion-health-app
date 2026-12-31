<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Support\CallBooking;
use App\Modules\Calls\Enums\Decision;
use App\Modules\Calls\Events\ConsultCallEnded;
use App\Modules\Calls\Events\ConsultMoved;
use App\Modules\Calls\Models\CallDrop;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Payments\Contracts\ConsultFinal;
use App\Modules\Payments\Contracts\RefundDoor;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The one place that writes the answer to "did the patient get enough?" and what follows from it, all in one transaction (plan-WP-16
 * decision 17, "Every end" rows 7 and 17 to 19): the decision on the try, the end of the consult, the booking, and the money owed. The
 * caller holds the locks of ConsultRows::lockWithBooking().
 *
 *   enough       ended, `enough`
 *   not enough   ended, `not_enough` with its sentence, and `refunds.not_enough_service_bp` owed back through the one door
 *   to office    ended without an outcome: the money waits, the consult stands on the list of the office
 *
 * With an outcome the consult begins to count for what its payer earns (ConsultFinal, plan-WP-14 decision 6). That never stops the end.
 */
final class FinishConsult
{
    public function __construct(
        private readonly CallStates $states,
        private readonly CallBooking $bookings,
        private readonly RefundDoor $refunds,
        private readonly ConsultFinal $final,
        private readonly CallNotices $notices,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  User|null  $by  null: the system, when the clock has run out or the call was long enough
     * @param  string|null  $note  the sentence of a "not enough"
     * @param  string|null  $reason  why the office decided so, for the audit
     */
    public function decide(Consult $consult, CallSession $session, Decision $decision, ?User $by, ?string $note = null, ?string $reason = null): void
    {
        if (! in_array($decision, [Decision::Enough, Decision::NotEnough, Decision::ToOffice], true)) {
            throw new LogicException("a consult does not end with {$decision->value}");
        }
        $isOffice = $session->decision === Decision::ToOffice->value;
        $before = ['decision' => $session->decision, 'service_outcome' => $consult->service_outcome];
        $session->forceFill(['decision' => $decision->value, 'decided_at' => $this->clock->now(), 'decided_by' => $by?->id, 'decided_by_system' => $by === null])->save();

        $outcome = match ($decision) {
            Decision::Enough => 'enough',
            Decision::NotEnough => 'not_enough',
            default => null,
        };
        $note = $outcome === 'not_enough' ? ($note ?? throw new LogicException('"not enough" needs a sentence')) : null;
        if ($isOffice) {
            $consult->forceFill(['service_outcome' => $outcome, 'service_outcome_note' => $note])->save();
        } else {
            $this->states->end($consult, $outcome, $note);
            $this->bookings->finish($consult->booking_id, $by);
            DB::afterCommit(static fn () => ConsultCallEnded::dispatch($consult->id));
        }
        CallDrop::query()->whereIn('call_session_id', CallSession::query()->select('id')->where('consult_id', $consult->id))->whereNull('outcome')
            ->when($outcome !== null, fn ($open) => $open->update(['outcome' => $outcome === 'enough' ? 'closed_enough' : 'refund', 'updated_at' => $this->clock->now()]));
        if ($decision === Decision::ToOffice) {
            $this->notices->office($consult);
        }
        if ($outcome === 'not_enough') {
            $part = $this->settings->int('refunds.not_enough_service_bp');
            if ($part > 0) {
                $this->refunds->owe($consult->booking_id, $part, 'call_not_enough');
            }
        }
        if ($outcome !== null) {
            $this->final->credit($consult->booking_id);
        }
        $this->audit->audit('call.decided', $session, $before, ['decision' => $decision->value, 'service_outcome' => $outcome, 'by_system' => $by === null], $reason);
        ConsultMoved::after($consult);
    }
}
