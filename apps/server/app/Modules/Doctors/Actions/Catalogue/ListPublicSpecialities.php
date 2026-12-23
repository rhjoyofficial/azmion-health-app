<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Catalogue;

use App\Modules\Doctors\Support\CatalogueCache;
use App\Modules\Doctors\Support\ListedDoctors;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * GET /api/v1/specialities (plan-WP-11 decision 25, FR-DOC-06): every active speciality with its department and the number of
 * doctors a guest may see in it, which may be none. The website's filter is another list: PublicDoctorDirectory::options().
 */
final class ListPublicSpecialities
{
    public function __construct(private readonly CatalogueCache $catalogue, private readonly ListedDoctors $listed) {}

    /** @return list<array<string, mixed>> */
    public function handle(): array
    {
        $doctors = DB::table('doctor_specialities as l')->join('doctors as d', 'd.id', '=', 'l.doctor_id')->whereRaw(...$this->listed->rule())
            ->groupBy('l.speciality_id')->selectRaw('l.speciality_id, count(*) AS doctors')->pluck('doctors', 'speciality_id');

        return array_map(function (array $speciality) use ($doctors): array {
            $count = $doctors[$speciality['id']] ?? 0;

            return [...$speciality, 'doctor_count' => is_numeric($count) ? (int) $count : 0];
        }, $this->catalogue->active(self::load(...)));
    }

    /** @return list<array<string, mixed>> */
    private static function load(): array
    {
        return array_values(DB::table('specialities as s')->join('departments as d', 'd.id', '=', 's.department_id')->where('s.is_active', true)
            ->orderBy('d.sort')->orderBy('d.name_en')->orderBy('s.sort')->orderBy('s.name_en')->orderBy('s.id')
            ->get(['s.id', 's.slug', 's.name_en', 's.name_bn', 's.is_gp', 'd.name_en as department_en', 'd.name_bn as department_bn'])
            ->map(fn (stdClass $row): array => [
                'id' => $row->id, 'slug' => $row->slug, 'name_en' => $row->name_en, 'name_bn' => $row->name_bn, 'is_gp' => $row->is_gp,
                'department' => ['name_en' => $row->department_en, 'name_bn' => $row->department_bn],
            ])->all());
    }
}
