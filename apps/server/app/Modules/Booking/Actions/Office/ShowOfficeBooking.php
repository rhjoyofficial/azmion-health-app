<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Office;

use App\Core\Http\ETag;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Http\Support\BookingParts;
use App\Modules\Booking\Http\Support\OfficeRows;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Policies\BookingPolicy;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Booking\Support\RefundRule;
use App\Modules\DoctorPortal\Support\Interventions;
use App\Modules\Payments\Contracts\RefundRequestDoor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** One booking on the page of the office (plan-WP-12 decisions 29 and 46). Every opening writes the access log. */
final class ShowOfficeBooking
{
    public function __construct(
        private readonly OfficeRows $rows,
        private readonly BookingParts $parts,
        private readonly BookingPolicy $policy,
        private readonly Interventions $interventions,
        private readonly Clock $clock,
        private readonly RefundRequestDoor $askRefund,
    ) {}

    /**
     * @return array<string, mixed> OfficeBookingPage
     *
     * @throws NotFoundHttpException
     */
    public function handle(User $viewer, string $bookingId): array
    {
        // The version first: a change while this page is made leaves it with an old version, never with a new one over old facts.
        $version = Str::isUuid($bookingId) ? ETag::of('bookings', $bookingId) : null;
        $booking = $version === null ? null : Booking::query()->find($bookingId);
        if ($booking === null) {
            throw new NotFoundHttpException;
        }
        $history = $booking->statusHistory()->orderBy('changed_at')->orderBy('id')->get();
        $staff = OfficeRows::staffNames(array_values($history->pluck('changed_by')->all()));
        $steps = [];
        foreach ($history as $step) {
            $steps[] = ['to' => $step->to_status, 'at' => CarbonImmutable::parse($step->changed_at)->toIso8601ZuluString(), 'byStaffName' => $staff[$step->changed_by] ?? null];
        }
        $byOffice = $booking->cancelled_by !== null && DB::table('users')->where('id', $booking->cancelled_by)->where('account_kind', 'staff')->exists();

        return [
            'booking' => $this->rows->ofPage($viewer, $booking),
            'version' => $version,
            'steps' => $steps,
            'earlier' => $this->parts->earlier($booking),
            'refund' => $this->parts->refund($booking),
            // Only the words of the office: what the patient's side wrote is not for it.
            'cancelReason' => $byOffice ? $booking->cancel_reason : null,
            'doctorOut' => $this->doctorOut($viewer, $booking),
            'cannotComeUrl' => $this->mayActForDoctor($viewer, $booking) ? "/admin/bookings/{$booking->id}/pass-doctors" : null,
            'cancel' => $this->cancel($viewer, $booking),
            'askRefundUrl' => $this->askRefund->of($viewer, $booking->id),
            'listUrl' => '/admin/bookings',
        ];
    }

    /**
     * What was done when the doctor could not come, with the words of the reason: they stand on the intervention and nowhere else
     * (plan-WP-19 decision 19), and only whoever may act for a doctor reads them. The patient's side never does.
     *
     * @return array{action: string, decision: string, at: string, byStaffName: string|null, reason: string|null}|null DoctorOutLine
     */
    private function doctorOut(User $viewer, Booking $booking): ?array
    {
        $last = $this->interventions->lastOf($booking->id);

        return $last === null ? null : [
            'action' => $last->action, 'decision' => $last->decision, 'at' => $last->createdAt->toIso8601ZuluString(),
            'byStaffName' => OfficeRows::staffNames([$last->actedBy])[$last->actedBy] ?? null,
            'reason' => $viewer->can(BookingPermissions::DOCTOR_OUT) ? $this->interventions->reasonOf($last->id) : null,
        ];
    }

    private function mayActForDoctor(User $viewer, Booking $booking): bool
    {
        return $booking->status === BookingStatus::Confirmed->value && $booking->slot_id !== null && $booking->scheduled_start !== null
            && $this->clock->now()->lessThan($booking->scheduled_start) && $this->policy->actForDoctor($viewer, $booking)->allowed();
    }

    /** @return array{url: string, ruleBp: int|null, ruleTaka: int|null}|null OfficeCancel; also after the start (decision 30) */
    private function cancel(User $viewer, Booking $booking): ?array
    {
        if (! in_array($booking->status, ['pending_payment', 'confirmed'], true) || ! $this->policy->changeAsOffice($viewer, $booking)->allowed()) {
            return null;
        }
        $share = $booking->status === 'confirmed' && $booking->scheduled_start !== null
            ? RefundRule::patientCancels($booking, $booking->moves()->get(), $this->clock->now(), $this->parts->doctorCannotCome($booking)) : null;

        return ['url' => "/admin/bookings/{$booking->id}/cancel", 'ruleBp' => $share?->bp, 'ruleTaka' => $this->parts->offeredBack($booking, $share)['backTaka']];
    }
}
