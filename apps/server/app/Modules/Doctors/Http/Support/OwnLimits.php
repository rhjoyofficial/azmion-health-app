<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support;

use App\Core\Settings\SettingsService;
use App\Modules\Doctors\Actions\Application\UploadCredential;

/** The limits and lists of a doctor's own forms, read by the page and by the check of what comes back. */
final class OwnLimits
{
    /** @var list<string> as `doctors_sex_check` names them */
    public const array SEXES = ['female', 'male', 'other'];

    public static function bioMaxChars(SettingsService $settings): int
    {
        $limit = $settings->json('text.max_chars')['default'] ?? null;

        return is_int($limit) ? $limit : 2000;
    }

    /** @return array{maxPictures: int, pictureMaxMb: int, pdfMaxMb: int, pdfMaxPages: int} */
    public static function upload(SettingsService $settings): array
    {
        return [
            'maxPictures' => UploadCredential::MAX_PICTURES,
            'pictureMaxMb' => $settings->int('uploads.max_original_mb'),
            'pdfMaxMb' => $settings->int('doctors.document_max_mb'),
            'pdfMaxPages' => $settings->int('doctors.document_max_pages'),
        ];
    }
}
