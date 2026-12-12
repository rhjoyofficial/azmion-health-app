<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\Foundation\PermissionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A permission key (spec/02 permissions); catalogue seeded in WP-07.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(PermissionFactory::class)]
final class Permission extends Model
{
    /** @use HasFactory<PermissionFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'permissions';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'touches_health_data' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsToMany<Role, $this> */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_permissions')->withTimestamps();
    }
}
