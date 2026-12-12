<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Foundation\UserRoleFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A role held by a login, maybe scoped (spec/02 user_roles). A trigger refuses a role of another account kind.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(UserRoleFactory::class)]
final class UserRole extends Model
{
    /** @use HasFactory<UserRoleFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'user_roles';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'revoked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Role, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
