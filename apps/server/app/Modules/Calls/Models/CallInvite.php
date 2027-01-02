<?php

declare(strict_types=1);

namespace App\Modules\Calls\Models;

use App\Core\Database\Casts\Bytea;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Calls\CallInviteFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An invite of a registered user into a consult with a code (spec/02 call_invites, FR-CALL-08, DR-03).
 * code_hash is the SHA-256 of the code, 32 raw bytes (plan-WP-04 decision 12).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $consult_id
 * @property string|null $invited_user_id
 * @property string $invited_by
 * @property string $code_hash
 * @property string|null $phone_hash
 * @property string|null $phone_last3
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $accepted_at
 * @property CarbonImmutable|null $revoked_at
 * @property int $wrong_tries
 * @property int|null $terms_version
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(CallInviteFactory::class)]
final class CallInvite extends Model
{
    /** @use HasFactory<CallInviteFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'call_invites';

    protected $guarded = [];

    protected $hidden = ['code_hash', 'phone_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'code_hash' => Bytea::class,
            'phone_hash' => Bytea::class,
            'expires_at' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'wrong_tries' => 'integer',
            'terms_version' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Consult, $this> */
    public function consult(): BelongsTo
    {
        return $this->belongsTo(Consult::class, 'consult_id');
    }

    /** @return BelongsTo<User, $this> */
    public function invitedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }
}
