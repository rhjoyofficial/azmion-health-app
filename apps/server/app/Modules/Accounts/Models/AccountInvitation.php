<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\Casts\Bytea;
use App\Core\Database\Casts\PgArray;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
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
 *
 * @property string $id
 * @property string $kind family_adult|caregiver|own_account
 * @property string $phone_hash blind index (BlindIndex::PHONE), raw bytes
 * @property string $phone_last3
 * @property string|null $family_group_id
 * @property string|null $person_id
 * @property string|null $relationship
 * @property list<string>|null $scopes
 * @property CarbonImmutable|null $link_valid_until
 * @property string|null $invite_code_hash
 * @property int $code_attempts
 * @property CarbonImmutable|null $sms_sent_at
 * @property string $invited_by
 * @property string $status pending|accepted|declined|cancelled|expired|void
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $responded_at
 * @property string|null $accepted_user_id
 * @property CarbonImmutable $created_at
 */
#[UseFactory(AccountInvitationFactory::class)]
final class AccountInvitation extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<AccountInvitationFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'account_invitations';

    protected $guarded = [];

    /** @return array<string, AuditField> agreed_for: the grown-up dependants for whom the sender said that they agreed (FamilySight) */
    public function auditFields(): array
    {
        return ['agreed_for' => AuditField::Clear];
    }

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
