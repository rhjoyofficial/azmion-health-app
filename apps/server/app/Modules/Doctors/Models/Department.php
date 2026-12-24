<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Foundation\Support\PermissionKeys;
use Database\Factories\Doctors\DepartmentFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A group of specialities (spec/02 departments).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(DepartmentFactory::class)]
final class Department extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<DepartmentFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'departments';

    protected $guarded = [];

    /** @return array<string, AuditField> */
    public function auditFields(): array
    {
        return [
            'name_en' => AuditField::Clear,
            'name_bn' => AuditField::Clear,
            'sort' => AuditField::Clear,
        ];
    }

    /**
     * Route binding and lists. Who manages the specialities.
     *
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, ?User $user): void
    {
        if (DoctorRows::staffHolds($user, PermissionKeys::SPECIALITIES_MANAGE)) {
            return;
        }

        $query->whereRaw('false');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'sort' => 'integer',
            'is_active' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<Speciality, $this> */
    public function specialities(): HasMany
    {
        return $this->hasMany(Speciality::class, 'department_id');
    }
}
