<?php

declare(strict_types=1);

namespace App\Modules\Perks\Models;

use App\Core\Database\Casts\Bytea;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Perks\InviteRedemptionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A new login that signed up with an invite code (spec/02 invite_redemptions, FR-BNC-05, RT-16). One inviter per new
 * login, never the code owner; qualified at the first paid purchase; the reward is the token-book invite_reward entry
 * of this row (database trigger), set once. Never deleted (plan-WP-05 decision 9, R2). reward_entry_id points at the
 * Core ledger: a uuid attribute.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(InviteRedemptionFactory::class)]
final class InviteRedemption extends Model
{
    /** @use HasFactory<InviteRedemptionFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'invite_redemptions';

    protected $guarded = [];

    protected $hidden = ['device_fingerprint_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'device_fingerprint_hash' => Bytea::class,
            'qualified_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<InviteCode, $this> */
    public function inviteCode(): BelongsTo
    {
        return $this->belongsTo(InviteCode::class, 'invite_code_id');
    }

    /** @return BelongsTo<User, $this> */
    public function invitee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invitee_user_id');
    }
}
