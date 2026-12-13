<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Models;

use Database\Factories\Doctors\DoctorSpecialityFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * A speciality a doctor practises (spec/02 doctor_specialities), keyed by (doctor_id, speciality_id).
 * A Pivot, not a ModuleRecord: the table has no id, so it has no public uuid and is never bound from a route.
 * Read and write it through Doctor::specialities() (attach, sync, updateExistingPivot).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(DoctorSpecialityFactory::class)]
final class DoctorSpeciality extends Pivot
{
    /** @use HasFactory<DoctorSpecialityFactory> */
    use HasFactory;

    protected $table = 'doctor_specialities';

    protected $guarded = [];

    public $incrementing = false;

    public $timestamps = true;

    /** Times are written with microseconds, like every ModuleRecord (columns are timestamptz(6)). */
    public function getDateFormat(): string
    {
        return 'Y-m-d H:i:s.uP';
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Doctor, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'doctor_id');
    }

    /** @return BelongsTo<Speciality, $this> */
    public function speciality(): BelongsTo
    {
        return $this->belongsTo(Speciality::class, 'speciality_id');
    }
}
