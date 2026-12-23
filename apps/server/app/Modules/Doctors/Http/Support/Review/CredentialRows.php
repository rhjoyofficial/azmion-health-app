<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support\Review;

use App\Core\Files\Models\StoredFile;
use App\Core\Http\PublicUrl;
use App\Models\User;
use App\Modules\Doctors\Enums\CredentialStatus;
use App\Modules\Doctors\Http\Support\CredentialFileAnswer;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorCredentialFile;
use App\Modules\Doctors\Models\DoctorDocumentType;
use App\Modules\Doctors\Policies\CredentialFilePolicy;
use App\Modules\Doctors\Support\RegistrationNumber;
use App\Modules\Doctors\Support\RequiredDocuments;

/**
 * The documents of a doctor as a reviewer sees them (`ReviewCredential`). No name a person typed for a file, no byte of it,
 * and exactly one of two: the signed link while the document waits in an open review, or the address that gives one for a
 * reason. CredentialFileAnswer decides which.
 *
 * @phpstan-import-type Bilingual from ReviewWords
 */
final class CredentialRows
{
    public function __construct(private readonly CredentialFileAnswer $answer, private readonly RequiredDocuments $required) {}

    /**
     * Newest first inside a kind, the kinds in the admin's order.
     *
     * @param  bool  $isOwn  the reader's own record: what a colleague noted about it is not sent (R9, M1)
     * @return list<array<string, mixed>>
     */
    public function of(User $reader, Doctor $doctor, bool $isOwn): array
    {
        $required = $this->required->of($doctor->id)->pluck('code')->all();
        $credentials = DoctorCredential::query()->with(['documentType', 'pages.file'])->where('doctor_id', $doctor->id)
            ->orderByDesc('created_at')->orderByDesc('id')->get()
            ->sortBy(fn (DoctorCredential $row): int => $row->documentType->sort ?? PHP_INT_MAX);

        return array_values($credentials->map(fn (DoctorCredential $row): array => [
            'id' => $row->id,
            'typeCode' => $row->type,
            'typeName' => $row->documentType === null ? ['bn' => $row->type, 'en' => $row->type] : ReviewWords::name($row->documentType),
            'isRequired' => in_array($row->type, $required, true),
            'status' => $row->status,
            // There is none in the table; this line keeps it so for an old row too.
            'number' => $row->type === DoctorDocumentType::NID ? null : $row->number,
            'issuedOn' => ReviewWords::day($row->issued_on),
            'expiresOn' => ReviewWords::day($row->expires_on),
            'hasExpiry' => $row->type === DoctorDocumentType::BMDC_REGISTRATION || (bool) $row->documentType?->has_expiry,
            'uploadedAt' => ReviewWords::time($row->created_at),
            'checkNote' => $isOwn ? null : $row->check_note,
            'isRenewal' => $row->replaces_id !== null,
            // The two marks stay when a changed name or number puts a document back to waiting; they are no acceptance.
            'wasAccepted' => ! $isOwn && $row->status === CredentialStatus::Pending->value && $row->verified_at !== null,
            'numberMatch' => $isOwn ? null : self::numberMatch($doctor, $row),
            'files' => $this->files($reader, $row),
        ])->all());
    }

    /** Only for a registration that waits or stands: an old one may show an old number. */
    private static function numberMatch(Doctor $doctor, DoctorCredential $row): ?string
    {
        return $row->type === DoctorDocumentType::BMDC_REGISTRATION && in_array($row->status, [CredentialStatus::Pending->value, CredentialStatus::Verified->value], true)
            ? RegistrationNumber::match($row->number, $doctor->bmdc_number)
            : null;
    }

    /** @return list<array{typeCode: string, typeName: Bilingual}> what stands between this doctor and an approval */
    public function missing(Doctor $doctor): array
    {
        // A document that waits is not missing: it is there to be judged.
        $waiting = DoctorCredential::query()->where('doctor_id', $doctor->id)->where('status', CredentialStatus::Pending->value)->pluck('type')->all();

        return array_values($this->required->missingForApproval($doctor->id, array_values(array_unique($waiting)))
            ->map(fn (DoctorDocumentType $type): array => ['typeCode' => $type->code, 'typeName' => ReviewWords::name($type)])->all());
    }

    /** @return list<array<string, mixed>> page 1 first */
    private function files(User $reader, DoctorCredential $credential): array
    {
        $pages = $credential->pages->filter(fn (DoctorCredentialFile $page): bool => $page->file !== null)
            ->map(fn (DoctorCredentialFile $page): array => [$page->file, $page->page_count])->values()->all();
        if ($pages === [] && $credential->file_id !== null) {
            $only = StoredFile::query()->find($credential->file_id);
            $pages = $only === null ? [] : [[$only, null]];
        }

        return array_values(array_map(function (array $page) use ($reader): array {
            [$file, $count] = $page;
            $isPicture = CredentialFilePolicy::isPicture($file);
            $link = $this->answer->link($reader, $file);

            return [
                'kind' => $isPicture ? 'picture' : 'pdf',
                'sizeBytes' => $file->size_bytes,
                'pageCount' => $isPicture ? null : ($count === null ? null : (int) $count),
                'link' => $link,
                'askLink' => $link === null ? PublicUrl::to("/admin/doctors/credential-files/{$file->id}/link") : null,
            ];
        }, $pages));
    }
}
