<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Http\ETag;
use App\Core\Http\PublicUrl;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Payments\Actions\Fees\ListFees;
use App\Modules\Payments\Support\FeeBounds;
use App\Modules\Payments\Support\FeeRowProps;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The props of AD-13 (`SpecialitiesPageProps`): the list of departments and specialities for whoever manages it, and the
 * prices of the specialities for whoever sets them. A block without its key is null and is never read.
 */
final class SpecialitiesPage
{
    public function __construct(
        private readonly Clock $clock,
        private readonly ListFees $fees,
        private readonly FeeBounds $bounds,
    ) {}

    /** @return array{catalogue: array<string, mixed>|null, fees: array<string, mixed>|null} */
    public function props(User $reader): array
    {
        $manages = DoctorRows::staffHolds($reader, PermissionKeys::SPECIALITIES_MANAGE);
        $setsFees = DoctorRows::staffHolds($reader, PermissionKeys::PAYMENT_SETTINGS_CHANGE);
        $specialities = DB::table('specialities as s')->join('departments as d', 'd.id', '=', 's.department_id')
            ->orderBy('d.sort')->orderBy('d.name_en')->orderBy('s.sort')->orderBy('s.name_en')->orderBy('s.id')
            ->get(['s.id', 's.name_en', 's.name_bn', 's.department_id', 's.is_gp', 's.sort', 's.is_active']);

        return [
            'catalogue' => $manages ? $this->catalogue($specialities) : null,
            'fees' => $setsFees ? $this->grids($specialities) : null,
        ];
    }

    /**
     * @param  Collection<int, stdClass>  $specialities
     * @return array<string, mixed>
     */
    private function catalogue(Collection $specialities): array
    {
        $primary = $this->doctors("d.status IN ('approved', 'suspended') AND l.is_primary");

        return [
            // One small query a row for its version: the list is a few dozen rows (AreaController does the same).
            'departments' => DB::table('departments')->orderBy('sort')->orderBy('name_en')->orderBy('id')->get()
                ->map(fn (stdClass $row): array => [
                    'id' => $row->id, 'name' => ['bn' => $row->name_bn, 'en' => $row->name_en], 'sort' => $row->sort, 'isActive' => $row->is_active,
                    'version' => (string) ETag::of('departments', $row->id), 'saveUrl' => PublicUrl::to("/admin/departments/{$row->id}"),
                ])->all(),
            'specialities' => $specialities->map(fn (stdClass $row): array => [
                'id' => $row->id, 'name' => ['bn' => $row->name_bn, 'en' => $row->name_en], 'departmentId' => $row->department_id,
                'isGp' => $row->is_gp, 'sort' => $row->sort, 'isActive' => $row->is_active, 'primaryDoctorCount' => $primary[$row->id] ?? 0,
                'version' => (string) ETag::of('specialities', $row->id), 'saveUrl' => PublicUrl::to("/admin/specialities/{$row->id}"),
            ])->all(),
            'createDepartment' => PublicUrl::to('/admin/departments'),
            'createSpeciality' => PublicUrl::to('/admin/specialities'),
            'documentTypes' => PublicUrl::to('/admin/doctor-document-types'),
        ];
    }

    /**
     * @param  Collection<int, stdClass>  $specialities
     * @return array<string, mixed>
     */
    private function grids(Collection $specialities): array
    {
        /** @var list<string> $ids */
        $ids = $specialities->pluck('id')->all();
        $prices = $this->fees->ofSpecialities($ids);
        $practised = $this->doctors("d.status = 'approved'");

        return [
            'grids' => $specialities->map(function (stdClass $row) use ($prices, $practised): array {
                $rows = $prices[$row->id] ?? [];

                return [
                    'id' => $row->id,
                    'name' => ['bn' => $row->name_bn, 'en' => $row->name_en],
                    'fees' => $rows,
                    // Doctors who practise it get no free times without a price for a scheduled consult (decision 29).
                    'isScheduledFeeMissing' => ($practised[$row->id] ?? 0) > 0
                        && array_filter($rows, fn (array $fee): bool => $fee['kind'] === 'scheduled' && ! $fee['isFuture']) === [],
                    'setFee' => FeeRowProps::write("/admin/specialities/{$row->id}/fees"),
                ];
            })->all(),
            'bounds' => $this->bounds->forPage(),
            'startDays' => FeeBounds::startDays($this->clock->now()),
        ];
    }

    /**
     * @param  literal-string  $condition
     * @return array<string, int> speciality id => how many doctors have it under this condition
     */
    private function doctors(string $condition): array
    {
        return DB::table('doctor_specialities as l')->join('doctors as d', 'd.id', '=', 'l.doctor_id')->whereRaw($condition)
            ->groupBy('l.speciality_id')->selectRaw('l.speciality_id, count(*) AS doctors')->pluck('doctors', 'speciality_id')
            ->map(fn (mixed $count): int => is_numeric($count) ? (int) $count : 0)->all();
    }
}
