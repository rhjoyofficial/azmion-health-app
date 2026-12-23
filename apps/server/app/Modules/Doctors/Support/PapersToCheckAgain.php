<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Modules\Doctors\Enums\CredentialStatus;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorDocumentType;
use App\Modules\Doctors\Models\Speciality;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LogicException;

/**
 * An accepted document proves what the application said when it was accepted (review of group B, H1). When the applicant
 * changes that afterwards, the document waits for a reviewer again. This class is the one place that says what a real change
 * is and which documents hang on it; the three Actions of the form call reset(), the page asks forPage() for its warning.
 *
 * - the name: every accepted document, each of them carries it;
 * - the BMDC number: the registration and the NID;
 * - a degree added or changed: every one but these two. The admin's list does not say which types prove a degree, and a type
 *   the admin adds must not slip through;
 * - a speciality added, or another one made the main one, unless it is general practice: the specialist certificate, and
 *   every type the list asks for because of such a speciality.
 */
final class PapersToCheckAgain
{
    /** The changes, each with its words for the log. */
    public const string NAME = 'name';

    public const string BMDC_NUMBER = 'BMDC number';

    public const string DEGREES = 'degrees';

    public const string SPECIALITIES = 'specialities';

    /** @var list<string> the documents that prove who the doctor is */
    private const array IDENTITY = [DoctorDocumentType::BMDC_REGISTRATION, DoctorDocumentType::NID];

    public function __construct(private readonly AuditLogger $audit) {}

    /** @return list<string> what really differs: spaces, dashes, capital letters and Bangla digits are no change */
    public static function identityChanges(Doctor $was, string $name, BmdcNumber $number): array
    {
        return array_keys(array_filter([
            self::NAME => Str::squish($was->full_name) !== Str::squish($name),
            self::BMDC_NUMBER => BmdcNumber::tryFrom($was->bmdc_number)?->key() !== $number->key(),
        ]));
    }

    /**
     * The order alone is no change, and taking a degree away claims nothing new.
     *
     * @param  array<array-key, array{degree: string, institute: string|null, year: int|null}>  $before
     * @param  array<array-key, array{degree: string, institute: string|null, year: int|null}>  $after
     * @return list<string>
     */
    public static function degreeChanges(array $before, array $after): array
    {
        $key = fn (array $row): string => Str::squish($row['degree'])."\n".Str::squish((string) $row['institute'])."\n".$row['year'];

        return array_diff(array_map($key, $after), array_map($key, $before)) === [] ? [] : [self::DEGREES];
    }

    /**
     * @param  list<string>  $before  speciality ids
     * @param  list<string>  $after
     * @return list<string>
     */
    public static function specialityChanges(array $before, ?string $primaryBefore, array $after, string $primaryAfter): array
    {
        $claimed = array_values(array_diff($after, $before));
        if ($primaryAfter !== $primaryBefore) {
            $claimed[] = $primaryAfter;
        }

        return $claimed !== [] && Speciality::query()->whereIn('id', $claimed)->where('is_gp', false)->exists() ? [self::SPECIALITIES] : [];
    }

    /**
     * Inside the transaction that holds the doctor's row. Only the status goes back: who accepted the document and when stays
     * on the row. It says that a reviewer relied on it, so RemoveDraftCredential leaves it there.
     *
     * @param  list<string>  $changes
     */
    public function reset(Doctor $doctor, array $changes): void
    {
        foreach ($changes === [] ? [] : $this->accepted($doctor) as $paper) {
            $why = array_values(array_filter($changes, fn (string $change): bool => self::proves($paper, $change)));
            if ($why === []) {
                continue;
            }
            $paper->update(['status' => CredentialStatus::Pending->value]);
            // A reviewer who has the document open must not decide on it for what the application said before.
            ETag::touch('doctor_credentials', $paper->id);
            $this->audit->audit('doctor_credential.reset', $paper, ['status' => CredentialStatus::Verified->value], [
                'status' => $paper->status, 'type' => $paper->type, 'number_masked' => $paper->maskedNumber(),
            ], 'changed after the acceptance: '.implode(', ', $why));
        }
    }

    /**
     * The ids of the accepted documents that each change lets wait again, and the specialities that ask for no certificate.
     *
     * @return array{name: list<string>, bmdcNumber: list<string>, degrees: list<string>, specialities: list<string>, generalPractice: list<string>}
     */
    public function forPage(Doctor $doctor): array
    {
        $accepted = $this->accepted($doctor);
        $ids = fn (string $change): array => array_values(
            $accepted->filter(fn (DoctorCredential $paper): bool => self::proves($paper, $change))->map(fn (DoctorCredential $paper): string => $paper->id)->all(),
        );

        return [
            'name' => $ids(self::NAME),
            'bmdcNumber' => $ids(self::BMDC_NUMBER),
            'degrees' => $ids(self::DEGREES),
            'specialities' => $ids(self::SPECIALITIES),
            'generalPractice' => array_values(Speciality::query()->where('is_active', true)->where('is_gp', true)->orderBy('id')->get()
                ->map(fn (Speciality $speciality): string => $speciality->id)->all()),
        ];
    }

    /** @return Collection<int, DoctorCredential> */
    private function accepted(Doctor $doctor): Collection
    {
        return $doctor->credentials()->with('documentType')->where('status', CredentialStatus::Verified->value)->orderBy('id')->get()->toBase();
    }

    private static function proves(DoctorCredential $paper, string $change): bool
    {
        return match ($change) {
            self::NAME => true,
            self::BMDC_NUMBER => in_array($paper->type, self::IDENTITY, true),
            self::DEGREES => ! in_array($paper->type, self::IDENTITY, true),
            self::SPECIALITIES => $paper->type === DoctorDocumentType::SPECIALIST_CERTIFICATE
                || $paper->documentType?->required_when === DoctorDocumentType::NON_GP_SPECIALITY,
            default => throw new LogicException("no such change: {$change}"),
        };
    }
}
