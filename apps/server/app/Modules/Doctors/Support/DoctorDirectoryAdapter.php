<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Directory\DirectoryOptions;
use App\Core\Directory\DoctorCard;
use App\Core\Directory\DoctorFee;
use App\Core\Directory\DoctorFilters;
use App\Core\Directory\DoctorPage;
use App\Core\Directory\DoctorProfile;
use App\Core\Directory\PublicDoctorDirectory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * What the public website and the patient pages read of doctors (plan-WP-11 decision 48; the rules are on the contract).
 * The rows come from DoctorDirectoryQuery; here they get the language of the page.
 */
final class DoctorDirectoryAdapter implements PublicDoctorDirectory
{
    private const int FEED_CHUNK = 1_000;

    public function __construct(private readonly DoctorDirectoryQuery $doctors, private readonly ListedDoctors $listed) {}

    public function list(DoctorFilters $filters, string $locale, ?string $cursor, int $limit): DoctorPage
    {
        $page = $this->doctors->page($filters, $cursor, $limit);
        $details = $this->doctors->details($page['rows']);

        return new DoctorPage(array_map(fn (stdClass $row): DoctorCard => self::card($row, $details, $locale), $page['rows']), $page['next'], $page['prev']);
    }

    public function find(string $idOrSlug, string $locale): ?DoctorProfile
    {
        $row = $this->doctors->one($idOrSlug);
        if ($row === null) {
            return null;
        }
        $details = $this->doctors->details([$row]);
        $names = array_column(array_map(fn (stdClass $speciality): array => ['id' => $speciality->id, 'name' => self::name($speciality, $locale)],
            $details['specialities'][$row->id] ?? []), 'name', 'id');
        [$first, $second] = $locale === 'bn' ? [$row->bio_bn, $row->bio_en] : [$row->bio_en, $row->bio_bn];

        return new DoctorProfile(
            self::card($row, $details, $locale),
            self::text($first) ?? self::text($second),
            array_map(fn (stdClass $one): array => ['degree' => $one->degree, 'institute' => $one->institute, 'year' => $one->year], $details['qualifications'][$row->id] ?? []),
            // Specialities and prices are two reads: one switched on in between has a price here and no name yet.
            array_map(fn (stdClass $fee): DoctorFee => new DoctorFee($names[$fee->speciality_id], $fee->booking_kind, $fee->mode, $fee->fee_taka), array_values(array_filter($this->doctors->feesOf($row->id), fn (stdClass $fee): bool => isset($names[$fee->speciality_id])))),
        );
    }

    public function options(string $locale): DirectoryOptions
    {
        [$listed, $values] = $this->listed->rule();
        $name = $locale === 'bn' ? 's.name_bn' : 's.name_en';
        $specialities = DB::table('specialities as s')->where('s.is_active', true)
            ->whereExists(fn ($query) => $query->from('doctor_specialities as l')->join('doctors as d', 'd.id', '=', 'l.doctor_id')
                ->whereColumn('l.speciality_id', 's.id')->whereRaw($listed, $values))
            ->orderBy('s.sort')->orderBy($name)->orderBy('s.id')->get(['s.slug', "{$name} as name"])
            ->map(fn (stdClass $row): array => ['slug' => (string) $row->slug, 'name' => (string) $row->name])->all();
        $column = fn (string $sql): array => array_map(fn (stdClass $row): string => (string) $row->value, DB::select($sql, $values));

        return new DirectoryOptions(
            array_values($specialities),
            array_values($column("SELECT DISTINCT l.code AS value FROM doctors d CROSS JOIN LATERAL unnest(d.languages) AS l(code) WHERE {$listed} ORDER BY 1")),
            array_values($column("SELECT DISTINCT d.sex AS value FROM doctors d WHERE {$listed} AND d.sex IN ('female', 'male') ORDER BY 1")),
        );
    }

    /** @return iterable<string> */
    public function publicIds(): iterable
    {
        [$listed, $values] = $this->listed->rule();
        $after = '00000000-0000-0000-0000-000000000000';
        do {
            $ids = DB::table('doctors as d')->whereRaw($listed, $values)->where('d.id', '>', $after)->orderBy('d.id')->limit(self::FEED_CHUNK)->pluck('d.id')->all();
            foreach ($ids as $id) {
                yield $after = (string) $id;
            }
        } while (count($ids) === self::FEED_CHUNK);
    }

    /** @param  array{specialities: array<string, list<stdClass>>, qualifications: array<string, list<stdClass>>}  $details */
    private static function card(stdClass $row, array $details, string $locale): DoctorCard
    {
        return new DoctorCard(
            id: $row->id,
            name: $row->full_name,
            title: $row->title,
            photoUrl: DoctorPhotoPath::of($row->photo_file_id),
            photoSmallUrl: DoctorPhotoPath::small($row->photo_file_id),
            specialities: array_map(fn (stdClass $speciality): string => self::name($speciality, $locale), $details['specialities'][$row->id] ?? []),
            qualificationLine: self::text(implode(', ', array_column($details['qualifications'][$row->id] ?? [], 'degree'))),
            bmdcNumber: $row->bmdc_number,
            languages: json_decode($row->languages, true, flags: JSON_THROW_ON_ERROR),
            sex: $row->sex,
            feeFromTaka: $row->fee_from_taka,
            nextFreeAt: $row->next_free_at === null ? null : CarbonImmutable::parse($row->next_free_at, 'UTC'),
            isSample: $row->is_sample,
        );
    }

    private static function name(stdClass $speciality, string $locale): string
    {
        return $locale === 'bn' ? $speciality->name_bn : $speciality->name_en;
    }

    private static function text(?string $text): ?string
    {
        return $text === null || trim($text) === '' ? null : $text;
    }
}
