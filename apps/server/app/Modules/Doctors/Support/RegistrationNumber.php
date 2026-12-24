<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Time\DigitStyle;
use App\Modules\Doctors\Enums\CredentialStatus;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorDocumentType;

/**
 * Is the number on a BMDC registration the number the doctor claims (review of W11-B, H1)? Two spellings of one number are
 * one, as in `doctors.bmdc_number_key`. A registration may be sent without a number; then there is nothing to compare, and
 * the page says that instead.
 */
final class RegistrationNumber
{
    public const string SAME = 'same';

    public const string OTHER = 'other';

    public const string NONE = 'none';

    public static function match(?string $onDocument, ?string $claimed): string
    {
        [$document, $claim] = [self::key($onDocument), self::key($claimed)];

        return match (true) {
            $document === '', $claim === '' => self::NONE,
            $document === $claim => self::SAME,
            default => self::OTHER,
        };
    }

    /**
     * @param  list<string>  $accepting  ids of the documents this very decision accepts
     * @param  string  $code  the words of the refusal: on an application the doctor corrects one of the two, on a doctor who
     *                        works here a reviewer corrects the number first
     *
     * @throws DoctorProblem 422
     */
    public static function assertSame(Doctor $doctor, array $accepting = [], string $code = 'registration_number_differs'): void
    {
        if (self::differs($doctor, $accepting)) {
            throw new DoctorProblem($code, 422, 'credentials', 'doctors_admin');
        }
    }

    /**
     * The registration that stands once these documents are accepted: one of them takes the place of an older one.
     *
     * @param  list<string>  $accepting
     */
    public static function differs(Doctor $doctor, array $accepting = []): bool
    {
        $registrations = DoctorCredential::query()->where('doctor_id', $doctor->id)->where('type', DoctorDocumentType::BMDC_REGISTRATION);
        $standing = (clone $registrations)->whereKey($accepting)->get();
        if ($standing->isEmpty()) {
            // Only the status says "accepted now": `verified_by` stays on a document that was put back to waiting.
            $standing = $registrations->where('status', CredentialStatus::Verified->value)->get();
        }

        return $standing->contains(fn (DoctorCredential $registration): bool => self::match($registration->number, $doctor->bmdc_number) === self::OTHER);
    }

    private static function key(?string $number): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', DigitStyle::Latin->apply((string) $number)));
    }
}
