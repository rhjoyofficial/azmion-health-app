<?php

declare(strict_types=1);

namespace App\Modules\Foundation\SignIn;

/**
 * Where a person signs in (plan-WP-07 decisions 9 and 24; the `auth_tickets.surface` values). Each surface accepts
 * its own account kinds: the patient web and app take patient accounts, the console and the doctor app doctor
 * accounts, the admin panel staff and partner accounts (R24).
 */
enum Surface: string
{
    case PatientWeb = 'patient_web';
    case Console = 'console';
    case Admin = 'admin';
    case PatientApp = 'patient_app';
    case DoctorApp = 'doctor_app';

    /** @return list<string> the `users.account_kind` values this surface signs in */
    public function accountKinds(): array
    {
        return match ($this) {
            self::PatientWeb, self::PatientApp => ['patient'],
            self::Console, self::DoctorApp => ['doctor'],
            self::Admin => ['staff', 'partner'],
        };
    }

    /**
     * The `otp_codes.audience` of a code sent here (departure B-A2): a code passes only on a surface of the same
     * audience, so a console code never signs in to the admin panel, and a patient code never to either.
     */
    public function audience(): string
    {
        return match ($this) {
            self::PatientWeb, self::PatientApp => 'patient',
            self::Console, self::DoctorApp => 'doctor',
            self::Admin => 'staff',
        };
    }

    /** Patient side: sign-up is open, so a code is always sent and the tries left may be shown (decision 7, R3). */
    public function isPatientSide(): bool
    {
        return $this === self::PatientWeb || $this === self::PatientApp;
    }
}
