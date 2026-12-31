<?php

declare(strict_types=1);

namespace App\Modules\Perks\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Perks\InviteCodeFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A login's own invite code (spec/02 invite_codes, FR-BNC-05): one per login, 6 to 16 capital letters and digits; the
 * owner never changes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $user_id
 * @property string $code
 */
#[UseFactory(InviteCodeFactory::class)]
final class InviteCode extends Model
{
    /** @use HasFactory<InviteCodeFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'invite_codes';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return HasMany<InviteRedemption, $this> */
    public function redemptions(): HasMany
    {
        return $this->hasMany(InviteRedemption::class, 'invite_code_id');
    }
}
