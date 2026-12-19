<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use Database\Factories\Foundation\RoleFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A role (spec/02 roles, spec/03 section 2): 15 system roles + custom staff roles.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 * The role editor's audit rows (plan-WP-09 decisions 32, 33) keep codes and permission keys in clear: they name
 * rights, never a person.
 */
#[UseFactory(RoleFactory::class)]
final class Role extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<RoleFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'roles';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
            'has_login' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return array<string, AuditField> */
    public function auditFields(): array
    {
        return [
            'added' => AuditField::Clear,
            'removed' => AuditField::Clear,
            'code' => AuditField::Clear,
            'name_en' => AuditField::Clear,
            'name_bn' => AuditField::Clear,
            'source_role_id' => AuditField::Clear,
            'based_on_role_id' => AuditField::Clear,
        ];
    }

    /** @return BelongsToMany<Permission, $this> */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'role_permissions')->withTimestamps();
    }
}
