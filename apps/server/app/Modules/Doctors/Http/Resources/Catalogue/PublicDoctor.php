<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Resources\Catalogue;

use App\Core\Http\PublicUrl;
use App\Modules\Doctors\Support\DoctorPhotoPath;
use Carbon\CarbonImmutable;
use stdClass;

/**
 * A listed doctor in the public API (plan-WP-11 decision 48), in both languages. Every field is named here one by one, so a
 * new column is never public by itself. There is no sex on it, as on the card of the website.
 *
 * @phpstan-type Details array{specialities: array<string, list<stdClass>>, qualifications: array<string, list<stdClass>>}
 */
final class PublicDoctor
{
    /**
     * @param  Details  $details
     * @param  array<string, array<string, string>>  $freeByMode
     * @return array<string, mixed>
     */
    public static function card(stdClass $row, array $details, array $freeByMode): array
    {
        $photo = fn (?string $path): ?string => $path === null ? null : PublicUrl::to($path);
        $degrees = implode(', ', array_column($details['qualifications'][$row->id] ?? [], 'degree'));

        return [
            'id' => $row->id,
            'name' => $row->full_name,
            'title' => $row->title,
            'photo_url' => $photo(DoctorPhotoPath::of($row->photo_file_id)),
            'photo_small_url' => $photo(DoctorPhotoPath::small($row->photo_file_id)),
            'specialities' => array_map(self::speciality(...), $details['specialities'][$row->id] ?? []),
            'qualification_line' => $degrees === '' ? null : $degrees,
            'bmdc_number' => $row->bmdc_number,
            'languages' => json_decode($row->languages, true, flags: JSON_THROW_ON_ERROR),
            'fee_from_taka' => $row->fee_from_taka,
            'next_free_at' => self::time($row->next_free_at),
            'modes' => array_keys($freeByMode[$row->id] ?? []),
            'is_sample' => $row->is_sample,
        ];
    }

    /**
     * @param  Details  $details
     * @param  array<string, array<string, string>>  $freeByMode
     * @param  list<stdClass>  $fees
     * @return array<string, mixed>
     */
    public static function profile(stdClass $row, array $details, array $freeByMode, array $fees): array
    {
        $specialities = array_column(array_map(fn (stdClass $one): array => ['id' => $one->id, 'shown' => self::speciality($one)], $details['specialities'][$row->id] ?? []), 'shown', 'id');
        $free = $freeByMode[$row->id] ?? [];

        return [
            ...self::card($row, $details, $freeByMode),
            'bio_en' => $row->bio_en,
            'bio_bn' => $row->bio_bn,
            'qualifications' => array_map(fn (stdClass $one): array => ['degree' => $one->degree, 'institute' => $one->institute, 'year' => $one->year], $details['qualifications'][$row->id] ?? []),
            // Specialities and prices are two reads: one switched on in between has a price here and no name yet.
            'fees' => array_map(fn (stdClass $fee): array => [
                'speciality' => $specialities[$fee->speciality_id], 'kind' => $fee->booking_kind, 'mode' => $fee->mode, 'fee_taka' => $fee->fee_taka,
            ], array_values(array_filter($fees, fn (stdClass $fee): bool => isset($specialities[$fee->speciality_id])))),
            'next_free_by_mode' => ['video' => self::time($free['video'] ?? null), 'audio' => self::time($free['audio'] ?? null)],
        ];
    }

    /** @return array{slug: string, name_en: string, name_bn: string} */
    private static function speciality(stdClass $speciality): array
    {
        return ['slug' => $speciality->slug, 'name_en' => $speciality->name_en, 'name_bn' => $speciality->name_bn];
    }

    private static function time(?string $utc): ?string
    {
        return $utc === null ? null : CarbonImmutable::parse($utc, 'UTC')->toIso8601ZuluString();
    }
}
