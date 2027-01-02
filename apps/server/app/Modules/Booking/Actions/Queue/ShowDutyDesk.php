<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Queue;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AuditContext;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Contracts\CallDoor;
use App\Modules\Booking\Enums\QueueStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Booking\Support\DutyPost;
use App\Modules\Booking\Support\LineReads;
use App\Modules\Booking\Support\PatientLine;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Doctors\Support\DutySeats;
use App\Modules\Payments\Gateway\GatewayBinding;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The page of the duty doctor: the switch, how many wait, the own offer, the own patient. Never another patient.
 *
 * Before the yes it says how the patient wants to talk and how long they have waited, and nothing else: a name or a sign would let a
 * doctor pick (plan-WP-12, threat T9). After it come name and ticked signs, and the reading is written into the access log.
 */
final class ShowDutyDesk
{
    public function __construct(
        private readonly DutyPost $post,
        private readonly DutySeats $seats,
        private readonly GatewayBinding $practice,
        private readonly AuditContext $context,
        private readonly LineReads $reads,
        private readonly CallDoor $call,
        private readonly Clock $clock,
    ) {}

    /** @return array<string, mixed> DutyDeskPage */
    public function handle(User $user): array
    {
        Gate::forUser($user)->authorize(BookingPermissions::QUEUE_READ_OWN);
        $doctorId = DoctorRows::ownIds($user)->value('id') ?? throw new NotFoundHttpException;
        // A doctor who is suspended keeps the page, as WP-11 keeps the page of the shifts, and sees no patient on it.
        $seat = ApprovedDoctor::idOf($user) === null ? null : $this->post->of($doctorId);

        return [
            'serverNow' => $this->clock->now()->toIso8601ZuluString(),
            'doctorId' => $doctorId,
            'shiftEndsAt' => $seat === null ? null : $seat['endsAt']->toIso8601ZuluString(),
            'switch' => $seat === null ? null : $seat['availability']->value,
            'statusUrl' => '/console/duty/status',
            'waiting' => $seat === null ? 0 : QueueEntry::query()->whereIn('status', QueueStatus::IN_LINE)->count(),
            'doctors' => $seat === null ? 0 : count($this->seats->present(ShiftKind::InstantGp)),
            'offer' => $seat === null ? null : $this->offer($doctorId),
            'patient' => $seat === null ? null : $this->patient($user, $doctorId),
            'boardUrl' => $seat === null ? null : '/console/duty/board',
            'lineUrl' => $seat !== null && $seat['isSupervisor'] && Gate::forUser($user)->allows(BookingPermissions::QUEUE_ASSIGN) ? '/console/duty/queue' : null,
        ];
    }

    /** @return array<string, mixed>|null DutyOffer; an offer whose seconds are over is none, though the runner has not looked yet */
    private function offer(string $doctorId): ?array
    {
        $entry = QueueEntry::query()->where('status', QueueStatus::Offered->value)->where('offered_doctor_id', $doctorId)
            ->whereRaw('offer_expires_at > ?::timestamptz', [PatientLine::text($this->clock->now())])->first();

        return $entry === null ? null : [
            'entryId' => $entry->id,
            'mode' => Booking::query()->whereKey($entry->booking_id)->value('mode'),
            'enteredAt' => $entry->entered_at->toIso8601ZuluString(),
            'expiresAt' => $entry->offer_expires_at?->toIso8601ZuluString(),
            'acceptUrl' => "/console/duty/offers/{$entry->id}/accept",
            'declineUrl' => "/console/duty/offers/{$entry->id}/decline",
        ];
    }

    /** @return array<string, mixed>|null DutyPatient */
    private function patient(User $user, string $doctorId): ?array
    {
        $entry = QueueEntry::query()->where('status', QueueStatus::Assigned->value)->where('assigned_doctor_id', $doctorId)->first();
        $booking = $entry === null ? null : Booking::query()->find($entry->booking_id);
        if ($entry === null || $booking === null) {
            return null;
        }
        $callUrl = $this->call->forDoctor($user, $booking->id);
        $this->context->setActorRole('DUT');
        $this->reads->log($user, [$booking->id => $booking->person_id], AccessBasis::Consult);

        return [
            'entryId' => $entry->id,
            'name' => DB::table('persons')->where('id', $booking->person_id)->value('display_name'),
            'mode' => $booking->mode,
            'label' => $booking->label,
            'assignedAt' => $entry->assigned_at?->toIso8601ZuluString(),
            'signs' => self::signs($booking),
            'bookingUrl' => "/console/bookings/{$booking->id}",
            'callUrl' => $callUrl,
            // Where there is a call, only its end ends the consult.
            'finishUrl' => $callUrl === null && $this->practice->practiceIsAllowed() && Route::has('console.duty.finish') ? "/console/duty/patients/{$entry->id}/finish" : null,
        ];
    }

    /** @return list<string> the danger signs that were ticked, in the language of the page */
    private static function signs(Booking $booking): array
    {
        if ($booking->danger_check_id === null) {
            return [];
        }

        return array_values(DB::table('danger_signs as s')->join('danger_sign_checks as c', fn ($join) => $join->whereRaw('s.id = ANY (c.ticked_sign_ids)'))
            ->where('c.id', $booking->danger_check_id)->orderBy('s.sort')->orderBy('s.id')->pluck(App::getLocale() === 'bn' ? 's.label_bn' : 's.label_en')->all());
    }
}
