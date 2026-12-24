<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Foundation\Support\PermissionKeys;
use Database\Factories\Doctors\SpecialityFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A medical speciality a patient can book (spec/02 specialities, FR-DOC-06). is_gp marks the instant queue.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(SpecialityFactory::class)]
final class Speciality extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<SpecialityFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'specialities';

    protected $guarded = [];

    /** @return array<string, AuditField> */
    public function auditFields(): array
    {
        return [
            'slug' => AuditField::Clear,
            'name_en' => AuditField::Clear,
            'name_bn' => AuditField::Clear,
            'sort' => AuditField::Clear,
        ];
    }

    /**
     * Route binding and lists. Who manages the specialities or sets fees. The public read has its own query.
     *
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, ?User $user): void
    {
        if (DoctorRows::staffHolds($user, PermissionKeys::SPECIALITIES_MANAGE, PermissionKeys::PAYMENT_SETTINGS_CHANGE)) {
            return;
        }

        $query->whereRaw('false');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_gp' => 'boolean',
            'sort' => 'integer',
            'is_active' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    /** @return BelongsToMany<Doctor, $this, DoctorSpeciality, 'link'> */
    public function doctors(): BelongsToMany
    {
        return $this->belongsToMany(Doctor::class, 'doctor_specialities', 'speciality_id', 'doctor_id')
            ->using(DoctorSpeciality::class)
            ->as('link')
            ->withPivot('is_primary')
            ->withTimestamps();
    }
}
