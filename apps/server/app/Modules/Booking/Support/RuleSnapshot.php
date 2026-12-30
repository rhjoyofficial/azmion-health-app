<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Booking\Models\Booking;
use LogicException;

/**
 * The cancel, move and no-show rules a patient was shown when they booked, kept on the booking (`bookings.rules`). A setting
 * that changes later has the effect "new records", so an old booking is judged by what stands here and never by today's value.
 */
final readonly class RuleSnapshot
{
    /** What now() reads, for SettingsService::readAhead() with the scope of the speciality. */
    public const array SETTINGS = [
        'refunds.patient_cancel_full_hours', 'refunds.patient_cancel_late_bp', 'booking.reschedule_min_hours', 'booking.max_reschedules', 'refunds.doctor_no_show_bp',
        'refunds.instant_queue_timeout_bp', 'noshow.patient_fee_kept_bp', 'noshow.patient_grace_minutes', 'noshow.doctor_grace_minutes',
        'refunds.queue_leave_bp', 'refunds.queue_leave_after_doctor_bp',
    ];

    /** Rules that came after the first bookings: one that was sold without them gives everything back. */
    private const array CAME_LATER = ['queueLeaveBp' => RefundShare::ALL, 'queueLeaveAfterDoctorBp' => RefundShare::ALL];

    private function __construct(
        /** From this many hours before the start a cancel gives everything back. */
        public int $fullRefundHours,
        /** The share of a later cancel, in basis points. */
        public int $lateRefundBp,
        /** In the last hours before the start nothing comes back, and the time can no longer be moved (CR-36). */
        public int $lastHours,
        public int $maxMoves,
        public int $doctorNoShowBp,
        public int $queueTimeoutBp,
        public int $patientFeeKeptBp,
        public int $patientGraceMinutes,
        public int $doctorGraceMinutes,
        /** Whoever leaves the instant line before a doctor said yes. */
        public int $queueLeaveBp,
        /** Whoever leaves it after a doctor said yes. */
        public int $queueLeaveAfterDoctorBp,
    ) {}

    public static function now(SettingsService $settings, string $specialityId): self
    {
        $scope = SettingScope::lookup(speciality: $specialityId);

        return new self(
            $settings->int('refunds.patient_cancel_full_hours', $scope),
            $settings->int('refunds.patient_cancel_late_bp', $scope),
            $settings->int('booking.reschedule_min_hours', $scope),
            $settings->int('booking.max_reschedules'),
            $settings->int('refunds.doctor_no_show_bp'),
            $settings->int('refunds.instant_queue_timeout_bp'),
            $settings->int('noshow.patient_fee_kept_bp', $scope),
            $settings->int('noshow.patient_grace_minutes', $scope),
            $settings->int('noshow.doctor_grace_minutes', $scope),
            $settings->int('refunds.queue_leave_bp'),
            $settings->int('refunds.queue_leave_after_doctor_bp'),
        );
    }

    public static function of(Booking $booking): self
    {
        $values = [];
        foreach (array_keys(get_class_vars(self::class)) as $name) {
            $value = $booking->rules[$name] ?? self::CAME_LATER[$name] ?? null;
            $values[$name] = is_int($value) ? $value : throw new LogicException("booking {$booking->id} was sold without the rule {$name}");
        }

        return new self(...$values);
    }

    /** @return array<string, int> what `bookings.rules` holds */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
