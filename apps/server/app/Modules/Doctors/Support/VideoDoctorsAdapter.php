<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Directory\VideoDoctor;
use App\Core\Directory\VideoDoctors;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

/** What the health videos ask about doctors (plan-WP-23 decision 19). Who is listed is the rule of the public list, asked here. */
final class VideoDoctorsAdapter implements VideoDoctors
{
    public function __construct(private readonly ListedDoctors $listed) {}

    public function visible(): array
    {
        return $this->listed->rule();
    }

    public function named(array $doctorIds, string $locale): array
    {
        if ($doctorIds === []) {
            return [];
        }
        [$listed, $values] = $this->listed->rule();

        return DB::table('doctors as d')->whereIn('d.id', array_unique($doctorIds))
            ->select(['d.id', 'd.title', 'd.full_name', 'd.bmdc_number', 'd.photo_file_id', 'd.credentials_valid_until'])
            ->selectRaw("({$listed}) AS is_listed", $values)
            ->get()
            ->mapWithKeys(fn (stdClass $row): array => [(string) $row->id => new VideoDoctor(
                id: $row->id,
                title: trim((string) $row->title) === '' ? null : trim((string) $row->title),
                name: (string) $row->full_name,
                bmdcNumber: (string) $row->bmdc_number,
                // The address of the photo answers only while the doctor is listed.
                photoSmallUrl: $row->is_listed === true ? DoctorPhotoPath::small($row->photo_file_id) : null,
                registeredUntil: $row->credentials_valid_until === null ? null : CarbonImmutable::parse($row->credentials_valid_until),
                isListed: $row->is_listed === true,
            )])->all();
    }
}
