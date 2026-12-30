<?php

declare(strict_types=1);

namespace App\Modules\Booking\Enums;

use App\Modules\Booking\Contracts\Presence;
use App\Modules\Booking\Support\BookingNotices;
use App\Modules\Booking\Support\RefundShare;
use App\Modules\Booking\Support\RuleSnapshot;
use Carbon\CarbonImmutable;

/** Who did not come: `no_show_records.party` (plan-WP-12 decision 41). Everything the rule says about each of the two stands here. */
enum NoShowParty: string
{
    case Doctor = 'doctor';
    case Patient = 'patient';

    /** The setting (plan-WP-19 Default 2), and its name in a record it decided: a later change of the setting changes no old record. */
    public const string FREE_AFTER_MOVE = 'noshow.free_after_doctor_move';

    /**
     * Whom the rule judges absent by now, with the minutes the booking was sold with. Nobody there at all is the doctor's:
     * CallPresence answers DoctorMissing for it.
     *
     * @param  CarbonImmutable  $from  the start of the consult, or the moment a doctor said yes
     */
    public static function absent(Presence $presence, RuleSnapshot $rules, CarbonImmutable $from, CarbonImmutable $now): ?self
    {
        $party = match ($presence) {
            Presence::Unknown, Presence::Both => null,
            Presence::DoctorMissing => self::Doctor,
            Presence::PatientMissing => self::Patient,
        };

        return $party !== null && $now->greaterThanOrEqualTo($from->addMinutes($party->graceMinutes($rules))) ? $party : null;
    }

    public function graceMinutes(RuleSnapshot $rules): int
    {
        return $this === self::Doctor ? $rules->doctorGraceMinutes : $rules->patientGraceMinutes;
    }

    /**
     * What the rule gives back.
     *
     * @param  bool  $isDoctorsTime  the patient did not come to a time the doctor chose and never said that it fits (FREE_AFTER_MOVE)
     */
    public function owed(RuleSnapshot $rules, bool $isDoctorsTime = false): RefundShare
    {
        return $this === self::Doctor
            ? new RefundShare($rules->doctorNoShowBp, RefundReason::DoctorNoShow)
            : new RefundShare($isDoctorsTime ? RefundShare::ALL : RefundShare::ALL - $rules->patientFeeKeptBp, RefundReason::PatientNoShow);
    }

    public function status(): BookingStatus
    {
        return $this === self::Doctor ? BookingStatus::NoShowDoctor : BookingStatus::NoShowPatient;
    }

    public function notice(): string
    {
        return $this === self::Doctor ? BookingNotices::NO_SHOW_DOCTOR : BookingNotices::NO_SHOW_PATIENT;
    }

    /** @return array<string, int> `no_show_records.rule_snapshot`: the settings that decided, as they were for this booking */
    public function rulesUsed(RuleSnapshot $rules, bool $isDoctorsTime = false): array
    {
        return $this === self::Doctor
            ? ['noshow.doctor_grace_minutes' => $rules->doctorGraceMinutes, 'refunds.doctor_no_show_bp' => $rules->doctorNoShowBp]
            : ['noshow.patient_fee_kept_bp' => $rules->patientFeeKeptBp, 'noshow.patient_grace_minutes' => $rules->patientGraceMinutes,
                ...($isDoctorsTime ? [self::FREE_AFTER_MOVE => 1] : [])];
    }
}
