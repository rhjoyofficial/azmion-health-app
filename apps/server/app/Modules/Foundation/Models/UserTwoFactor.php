<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Foundation\UserTwoFactorFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The second sign-in step of a login (spec/02 user_two_factor; CR-05, RT-18).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $user_id
 * @property string $method pin|totp
 * @property string|null $secret_enc
 * @property string|null $recovery_codes_enc encrypted JSON list of recovery code hashes
 * @property string|null $pending_secret_enc
 * @property int|null $totp_last_step
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $enrol_until
 * @property string|null $enrol_opened_by
 * @property bool $enabled
 * @property CarbonImmutable|null $disabled_at
 * @property string|null $disabled_reason
 * @property CarbonImmutable|null $last_used_at
 */
#[UseFactory(UserTwoFactorFactory::class)]
final class UserTwoFactor extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<UserTwoFactorFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'user_two_factor';

    protected $guarded = [];

    protected $hidden = ['secret_enc', 'recovery_codes_enc', 'pending_secret_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'secret_enc' => 'encrypted',
            'recovery_codes_enc' => 'encrypted',
            'pending_secret_enc' => 'encrypted',
            'totp_last_step' => 'integer',
            'confirmed_at' => 'immutable_datetime',
            'enrol_until' => 'immutable_datetime',
            'enabled' => 'boolean',
            'disabled_at' => 'immutable_datetime',
            'last_used_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** The audit trail shows the method and the on/off state in clear; secrets stay "<changed>" (encrypted casts). */
    public function auditFields(): array
    {
        return [
            'method' => AuditField::Clear,
            'enabled' => AuditField::Clear,
            'disabled_reason' => AuditField::Clear,
            'recovery_codes_left' => AuditField::Clear,
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
