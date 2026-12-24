<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Catalogue;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Ui\Words;
use App\Modules\Doctors\Actions\Review\RecomputeBookability;
use App\Modules\Doctors\Jobs\ReconcileDoctorSlotsJob;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Doctors\Support\Catalogue;
use App\Modules\Doctors\Support\CatalogueCache;
use App\Modules\Doctors\Support\SpecialityDoctors;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Adds a speciality, renames it, moves it or switches it off (plan-WP-11 decision 25). It is never deleted. Its slug is made
 * once from the English name and stays, because links and filters use it.
 *
 * It can not go off while a working doctor has it as the primary one, and one speciality for general practice always stays:
 * the instant queue needs it. When it goes on or off, the free times of every doctor who uses it follow (R12, point 5).
 *
 * @phpstan-type SpecialityValues array{name_en: string, name_bn: string, department_id: string, is_gp: bool, sort: int, is_active: bool}
 */
final class SaveSpeciality
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly CatalogueCache $cache,
        private readonly RecomputeBookability $bookability,
    ) {}

    /** @param  SpecialityValues  $values */
    public function create(array $values): Speciality
    {
        return DB::transaction(function () use ($values): Speciality {
            Catalogue::lock();
            Catalogue::assertNamesFree('specialities', $values, null);
            $this->assertDepartment($values);
            $speciality = Speciality::query()->create([...$values, 'slug' => $this->slug($values['name_en'])]);
            $this->audit->audit('speciality.created', $speciality, [], [...$values, 'slug' => $speciality->slug]);
            $this->cache->changing();

            return $speciality;
        }, 3);
    }

    /**
     * @param  SpecialityValues  $values
     *
     * @throws StaleWrite
     * @throws ModelNotFoundException<Speciality>
     * @throws ValidationException on a name, department_id, is_gp, is_active or reason
     */
    public function update(string $specialityId, array $values, string $version, ?string $reason): void
    {
        DB::transaction(function () use ($specialityId, $values, $version, $reason): void {
            Catalogue::lock();
            $speciality = Speciality::query()->findOrFail($specialityId);
            ETag::check('specialities', $speciality->id, $version);
            $before = [
                'name_en' => $speciality->name_en, 'name_bn' => $speciality->name_bn, 'department_id' => $speciality->department_id,
                'is_gp' => $speciality->is_gp, 'sort' => $speciality->sort, 'is_active' => $speciality->is_active,
            ];
            if ($before === $values) {
                return;
            }
            Catalogue::assertNamesFree('specialities', $values, $speciality->id);
            $this->assertDepartment($values);
            $this->assertGeneralPracticeStays($speciality->id, $before, $values);
            if ($before['is_active'] && ! $values['is_active']) {
                $reason = Catalogue::assertReason($reason);
                $this->assertNobodysPrimary($speciality->id);
            }

            DB::table('specialities')->where('id', $speciality->id)->update($values);
            ETag::touch('specialities', $speciality->id);
            $isSwitched = $before['is_active'] !== $values['is_active'];
            $this->audit->audit(! $isSwitched ? 'speciality.updated' : ($values['is_active'] ? 'speciality.switched_on' : 'speciality.switched_off'),
                $speciality, $before, $values, $reason);
            $this->cache->changing();
            if ($isSwitched) {
                $this->followDoctors($speciality->id);
            }
        }, 3);
    }

    /** Approved doctors who have it as the primary one may become bookable again; everybody else's free times follow later. */
    private function followDoctors(string $specialityId): void
    {
        $doctors = SpecialityDoctors::ids($specialityId);
        $primary = DB::table('doctor_specialities')->where('speciality_id', $specialityId)->where('is_primary', true)
            ->whereIn('doctor_id', $doctors)->orderBy('doctor_id')->pluck('doctor_id')->all();
        foreach ($primary as $doctorId) {
            $this->bookability->handle((string) $doctorId);
        }
        ReconcileDoctorSlotsJob::queueFor(array_values(array_diff($doctors, $primary)));
    }

    /** @param  SpecialityValues  $values */
    private function assertDepartment(array $values): void
    {
        $department = DB::table('departments')->where('id', $values['department_id'])->first(['is_active']);
        if ($department === null) {
            throw ValidationException::withMessages(['department_id' => [Words::get('fees.error.choice')]]);
        }
        if ($values['is_active'] && $department->is_active !== true) {
            throw ValidationException::withMessages(['department_id' => [Words::get('fees.error.department_off')]]);
        }
    }

    /**
     * @param  SpecialityValues  $before
     * @param  SpecialityValues  $after
     */
    private function assertGeneralPracticeStays(string $specialityId, array $before, array $after): void
    {
        if (! $before['is_gp'] || ! $before['is_active'] || ($after['is_gp'] && $after['is_active'])) {
            return;
        }
        if (DB::table('specialities')->where('is_gp', true)->where('is_active', true)->where('id', '<>', $specialityId)->doesntExist()) {
            throw ValidationException::withMessages([$after['is_gp'] ? 'is_active' : 'is_gp' => [Words::get('fees.error.last_gp')]]);
        }
    }

    private function assertNobodysPrimary(string $specialityId): void
    {
        $doctors = SpecialityDoctors::primaryCount($specialityId);
        if ($doctors > 0) {
            throw ValidationException::withMessages(['is_active' => [Words::get('fees.error.speciality_in_use', ['n' => $doctors])]]);
        }
    }

    private function slug(string $nameEn): string
    {
        $base = Str::limit(Str::slug($nameEn), 60, '');
        if ($base === '') {
            throw ValidationException::withMessages(['name_en' => [Words::get('fees.error.name_latin')]]);
        }
        $taken = DB::table('specialities')->where('slug', 'like', $base.'%')->pluck('slug')->all();
        for ($slug = $base, $n = 2; in_array($slug, $taken, true); $n++) {
            $slug = "{$base}-{$n}";
        }

        return $slug;
    }
}
