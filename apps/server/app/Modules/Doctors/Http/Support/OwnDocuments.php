<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support;

use App\Core\Files\FileStore;
use App\Core\Http\PublicUrl;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Doctors\Enums\CredentialStatus;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorCredentialFile;
use App\Modules\Doctors\Models\DoctorDocumentType;
use App\Modules\Doctors\Policies\CredentialFilePolicy;
use App\Modules\Doctors\Support\OwnDocumentWindow;
use App\Modules\Doctors\Support\RequiredDocuments;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * A doctor's own documents as the pages of the console need them (plan-WP-11 decisions 14, 15, 16; doctors-pages.d.ts). For
 * the OWNER only. What never leaves here: a byte of a file, a file id, the number of an NID, a reviewer's note to a
 * colleague, and the name of whoever decided.
 *
 * @phpstan-type OwnCredential array{id: string, typeCode: string, typeName: array{bn: string, en: string}, status: string, number: string|null, issuedOn: string|null, expiresOn: string|null, uploadedAt: string, refusedReason: string|null, files: list<array<string, mixed>>, removeUrl: string|null}
 */
final class OwnDocuments
{
    public function __construct(
        private readonly FileStore $files,
        private readonly CredentialFileAnswer $answer,
        private readonly OwnDocumentWindow $window,
        private readonly RequiredDocuments $required,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /**
     * Newest first.
     *
     * @param  bool  $isEditable  the application can still be changed: a document that waits can be taken out
     * @return list<OwnCredential>
     */
    public function credentials(User $user, Doctor $doctor, bool $isEditable): array
    {
        return array_values($this->rows($doctor)->map(fn (DoctorCredential $c): array => $this->credential($user, $c, $isEditable))->all());
    }

    /**
     * The same rows for DC-26, with what a doctor can do about each.
     *
     * @return list<array<string, mixed>>
     */
    public function credentialsToRenew(User $user, Doctor $doctor): array
    {
        $rows = $this->rows($doctor);
        $beingRenewed = $rows->where('status', CredentialStatus::Pending->value)->pluck('replaces_id')->filter()->all();
        $warnFrom = DhakaTime::date($this->clock->now()->addDays($this->settings->int('doctors.credential_warn_days')));

        return array_values($rows->map(function (DoctorCredential $c) use ($user, $beingRenewed, $warnFrom): array {
            $isVerified = $c->status === CredentialStatus::Verified->value;

            return [
                ...$this->credential($user, $c, false),
                'isDueSoon' => $isVerified && $c->expires_on !== null && self::day($c->expires_on) <= $warnFrom,
                'canRenew' => $isVerified && ! in_array($c->id, $beingRenewed, true),
            ];
        })->all());
    }

    /** @return list<array{typeCode: string, typeName: array{bn: string, en: string}}> asked for, and nothing accepted or waiting */
    public function missing(Doctor $doctor): array
    {
        return array_values($this->required->missingForSubmit($doctor->id)
            ->map(fn (DoctorDocumentType $type): array => ['typeCode' => $type->code, 'typeName' => self::nameOf($type)])->all());
    }

    /** @return list<array<string, mixed>> the types that are not switched off, in the admin's order */
    public function types(Doctor $doctor): array
    {
        $asked = $this->required->of($doctor->id)->pluck('code')->all();

        return array_values(DoctorDocumentType::query()->where('is_active', true)->orderBy('sort')->orderBy('code')->get()
            ->map(fn (DoctorDocumentType $type): array => [
                'code' => $type->code,
                'name' => self::nameOf($type),
                'isRequired' => in_array($type->code, $asked, true),
                'accepts' => $type->accepts,
                'hasNumber' => $type->has_number && $type->code !== DoctorDocumentType::NID,
                'hasExpiry' => $type->has_expiry,
            ])->all());
    }

    /** @return Collection<int, DoctorCredential> */
    private function rows(Doctor $doctor): Collection
    {
        return $doctor->credentials()->with(['documentType', 'pages.file'])->orderByDesc('created_at')->orderByDesc('id')->get()->toBase();
    }

    /** @return OwnCredential */
    private function credential(User $user, DoctorCredential $credential, bool $isEditable): array
    {
        $isPending = $credential->status === CredentialStatus::Pending->value;

        return [
            'id' => $credential->id,
            'typeCode' => $credential->type,
            'typeName' => self::nameOf($credential->documentType),
            'status' => $credential->status,
            // The database holds none for an NID; this line keeps it so whatever a row says (decision 15).
            'number' => $credential->type === DoctorDocumentType::NID ? null : $credential->number,
            'issuedOn' => self::day($credential->issued_on),
            'expiresOn' => self::day($credential->expires_on),
            'uploadedAt' => $credential->created_at->toIso8601ZuluString(),
            // A note on any other status was written for colleagues (R9 (4)).
            'refusedReason' => $credential->status === CredentialStatus::Rejected->value ? $credential->check_note : null,
            'files' => array_values($credential->pages->map(fn (DoctorCredentialFile $page): array => $this->file($user, $page))->all()),
            // One that was accepted once stays (RemoveDraftCredential).
            'removeUrl' => $isEditable && $isPending && $credential->verified_at === null ? PublicUrl::to("/console/application/credentials/{$credential->id}") : null,
        ];
    }

    /** @return array<string, mixed> */
    private function file(User $user, DoctorCredentialFile $page): array
    {
        $isPicture = CredentialFilePolicy::isPicture($page->file);
        $link = $this->answer->link($user, $page->file);
        $check = $link === null ? $this->answer->check($page->file) : null;

        return [
            'kind' => $isPicture ? 'picture' : 'pdf',
            'name' => $isPicture ? null : $this->files->originalName($page->file),
            'sizeBytes' => $page->file->size_bytes,
            'pageCount' => $page->page_count,
            'uploadedAt' => $page->file->created_at->toIso8601ZuluString(),
            // A time without a link would promise what the server refuses, in the last second of the window.
            'openUntil' => $isPicture || $link === null ? null : $this->window->openUntil($page->file)?->toIso8601ZuluString(),
            'link' => $link,
            ...($check === null ? [] : ['check' => $check]),
        ];
    }

    /** @return array{bn: string, en: string} */
    private static function nameOf(DoctorDocumentType $type): array
    {
        return ['bn' => $type->name_bn, 'en' => $type->name_en];
    }

    private static function day(mixed $date): ?string
    {
        return CarbonImmutable::make($date)?->toDateString();
    }
}
