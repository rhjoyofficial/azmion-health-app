<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Admin\AreaFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Gate;

/**
 * An administrative area of Bangladesh (spec/02 areas, FHIR Location; BR-14, FR-ADM-04): country > division >
 * district > upazila > union, coded by the BBS geocode. `in_coverage` marks the upazilas the service covers.
 * The database refuses a parent that is not exactly one level up and any change of level, parent or code (a moved
 * area is a new row, plan-WP-05 decision 2 as amended by R13).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 * Area facts are public reference data (BBS geocodes and place names), so the audit log keeps them in clear
 * (plan-WP-09 decisions 22 and 23: coverage switches, renames, the import summary).
 */
#[UseFactory(AreaFactory::class)]
final class Area extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<AreaFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'areas';

    protected $guarded = [];

    /** @return array<string, AuditField> */
    public function auditFields(): array
    {
        return [
            'in_coverage' => AuditField::Clear, 'name_bn' => AuditField::Clear, 'name_en' => AuditField::Clear,
            'sort' => AuditField::Clear, 'code' => AuditField::Clear, 'level' => AuditField::Clear,
            'added' => AuditField::Clear, 'codes' => AuditField::Clear,
        ];
    }

    /**
     * Route binding (plan-WP-09 decision 23): the AD-34 routes bind an area for whoever may manage areas (OPS, ADM);
     * nobody else reaches a row through a route. Pickers read areas through Core AreaTree, never through this model.
     *
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, ?User $user): void
    {
        if ($user === null || ! Gate::forUser($user)->allows('admin.areas.manage')) {
            $query->whereRaw('false');
        }
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'in_coverage' => 'boolean',
            'sort' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<self, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<self, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }
}
