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

    /** The doctor app takes only accounts holding one of these roles (decision 24, RL-13, RT-17). */
    public const array DOCTOR_APP_ROLES = ['DOC', 'DUT', 'SUP'];

    /** The web surfaces have a session and pages; the apps have tokens only (decision 24, R8). */
    public function isWeb(): bool
    {
        return in_array($this, [self::PatientWeb, self::Console, self::Admin], true);
    }

    /** The `device_sessions.app` value of a sign-in here (decision 22). */
    public function app(): string
    {
        return match ($this) {
            self::PatientApp => 'patient_app',
            self::DoctorApp => 'doctor_app',
            default => 'web',
        };
    }

    /** The URL prefix of a web surface (`app`, `console`, `admin`); null for the apps. */
    public function prefix(): ?string
    {
        return match ($this) {
            self::PatientWeb => 'app',
            self::Console => 'console',
            self::Admin => 'admin',
            default => null,
        };
    }

    /** The web surface of a URL prefix, or null. */
    public static function fromPrefix(string $prefix): ?self
    {
        return match ($prefix) {
            'app' => self::PatientWeb,
            'console' => self::Console,
            'admin' => self::Admin,
            default => null,
        };
    }

    /** The web surface that signs in this account kind (decision 24): patient /app, doctor /console, staff and partner /admin. */
    public static function webFor(string $accountKind): self
    {
        return match ($accountKind) {
            'patient' => self::PatientWeb,
            'doctor' => self::Console,
            default => self::Admin,
        };
    }

    public function accepts(string $accountKind): bool
    {
        return in_array($accountKind, $this->accountKinds(), true);
    }

    /** The Sanctum ability of an app token minted here (decision 28); null on the web. */
    public function ability(): ?string
    {
        return match ($this) {
            self::PatientApp => 'app:patient',
            self::DoctorApp => 'app:doctor',
            default => null,
        };
    }

    /** The trust cookie per account kind (decision 21): `dorodi_device_patient`, `_doctor`, `_staff`, `_partner`. */
    public static function trustCookie(string $accountKind): string
    {
        return 'dorodi_device_'.(in_array($accountKind, ['patient', 'doctor', 'staff', 'partner'], true) ? $accountKind : 'patient');
    }
}
