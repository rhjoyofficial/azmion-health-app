<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Accounts\FamilyGroupFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A family (spec/02 family_groups). max_members_snapshot is the setting at creation; later changes apply to new groups.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $holder_member_id the live holder row (003010)
 */
#[UseFactory(FamilyGroupFactory::class)]
final class FamilyGroup extends Model
{
    /** @use HasFactory<FamilyGroupFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'family_groups';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'max_members_snapshot' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function holder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'holder_user_id');
    }

    /** @return HasMany<FamilyMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(FamilyMember::class, 'family_group_id');
    }
}
