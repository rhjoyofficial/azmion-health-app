<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Core\Database\Casts\Bytea;
use App\Core\Database\Casts\PgArray;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Accounts\AccountInvitationFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One invitation of the three kinds (plan-WP-08 decision 14, migration 003000): `family_adult` (a group), `caregiver`
 * (a cared-for person, with scopes and an optional link end) and `own_account` (a dependant's move to their own login).
 * The invitee is found by `phone_hash` only; `invite_code_hash` is InviteCodeMac of (id, the 6-digit code the inviter
 * passes on by voice). Plain model: the Actions in Actions/Invitations own the rules.
 */
#[UseFactory(AccountInvitationFactory::class)]
final class AccountInvitation extends Model
{
    /** @use HasFactory<AccountInvitationFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'account_invitations';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'phone_hash' => Bytea::class,
            'invite_code_hash' => Bytea::class,
            'scopes' => PgArray::class,
            'code_attempts' => 'integer',
            'link_valid_until' => 'immutable_datetime',
            'sms_sent_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'responded_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<FamilyGroup, $this> */
    public function familyGroup(): BelongsTo
    {
        return $this->belongsTo(FamilyGroup::class, 'family_group_id');
    }

    /** @return BelongsTo<Person, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'person_id');
    }

    /** @return BelongsTo<User, $this> */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }
}
