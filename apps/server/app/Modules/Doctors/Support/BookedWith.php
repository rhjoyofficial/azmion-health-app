<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What another module shows of the doctor and the time of a booking that exists (plan-WP-12, pages). It asks nothing about the
 * list: a doctor who was hidden, suspended or has left is still the doctor of the booking. An erased one has no name any more.
 * Each question takes many ids, so a list of 20 rows asks once.
 *
 * @phpstan-type DoctorLine array{name: string|null, title: string|null, photoSmallUrl: string|null, bmdcNumber: string|null}
 */
final class BookedWith
{
    /**
     * @param  list<string>  $doctorIds
     * @return array<string, DoctorLine> by doctor id
     */
    public function doctors(array $doctorIds): array
    {
        $lines = [];
        foreach (DB::table('doctors')->whereIn('id', $doctorIds)->get(['id', 'title', 'full_name', 'photo_file_id', 'bmdc_number', 'erased_at']) as $row) {
            $gone = $row->erased_at !== null;
            $lines[$row->id] = [
                'name' => $gone ? null : $row->full_name,
                'title' => $gone ? null : $row->title,
                'photoSmallUrl' => $gone ? null : DoctorPhotoPath::small($row->photo_file_id),
                'bmdcNumber' => $gone ? null : $row->bmdc_number,
            ];
        }

        return $lines;
    }

    /**
     * A doctor as they are introduced to their patient before a call: name, degrees and BMDC number are what the law wants shown.
     *
     * @return array{name: string, degrees: string|null, bmdcNumber: string, photoUrl: string|null}|null
     */
    public function introduced(string $doctorId): ?array
    {
        $row = DB::table('doctors')->where('id', $doctorId)->whereNull('erased_at')->first(['title', 'full_name', 'photo_file_id', 'bmdc_number']);
        if ($row === null) {
            return null;
        }
        $degrees = DB::table('doctor_qualifications')->where('doctor_id', $doctorId)->orderBy('sort')->orderBy('id')->pluck('degree')->implode(', ');

        return [
            'name' => trim("{$row->title} {$row->full_name}"),
            'degrees' => $degrees === '' ? null : $degrees,
            'bmdcNumber' => $row->bmdc_number,
            'photoUrl' => DoctorPhotoPath::of($row->photo_file_id),
        ];
    }

    /**
     * @param  list<string>  $specialityIds
     * @param  string  $locale  bn, else English
     * @return array<string, string> the names by id, also of one that is switched off now
     */
    public function specialities(array $specialityIds, string $locale): array
    {
        return DB::table('specialities')->whereIn('id', $specialityIds)->pluck($locale === 'bn' ? 'name_bn' : 'name_en', 'id')->all();
    }

    /**
     * @param  list<string>  $slotIds
     * @return array<string, CarbonImmutable> when each time ends
     */
    public function ends(array $slotIds): array
    {
        return DB::table('slots')->whereIn('id', $slotIds)->pluck('ends_at', 'id')
            ->map(fn (string $end): CarbonImmutable => CarbonImmutable::parse($end)->utc())->all();
    }
}
