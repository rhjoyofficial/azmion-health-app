<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database\Casts\Bytea;
use App\Core\Database\Casts\PgArray;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;

/**
 * Every login (spec/02 users, M01): patient, family adult, caregiver, doctor, partner user, staff. One login = one
 * account kind (RT-17). A shared kernel model that stays in App\Models (plan-WP-07 decision 1, a departure from
 * plan-WP-03 decision 6): Core and every module point at users, and Laravel's auth provider needs it.
 *
 * Nobody signs in with a password (spec/03 5.1, RT-18): the starter kit's name, password, remember token, email
 * check, two-factor columns and passkeys are gone (migration 2026_12_15_002000). Sign-in is a phone code plus the
 * PIN or the staff second step, run by the Foundation module. Laravel's Notifiable is not used: notifications go
 * through the Core Notifier (WP-02 departure 14), so nothing here routes Laravel notifications.
 *
 * @property string $id
 * @property string $account_kind patient|doctor|partner|staff
 * @property list<string> $ui_chosen the display columns the person really chose (plan-WP-08 decision 10)
 * @property string|null $phone_enc E.164 phone, encrypted
 * @property string|null $phone_hash blind index (BlindIndex::PHONE), raw bytes
 * @property string|null $frozen_phone_hash the number whose link locked the account, raw bytes; only while locked (plan-WP-08 decision 37)
 * @property string|null $pin_hash argon2id over the peppered PIN (Foundation PinHasher)
 * @property string $locale bn|en
 * @property string $digits latin|bangla
 * @property bool $low_data_mode
 * @property bool $large_text
 * @property bool $two_factor_required
 * @property string $status active|locked|closed|erased
 * @property Carbon|null $erased_at
 * @property bool $consent_check_due
 * @property Carbon|null $last_login_at
 * @property Carbon|null $closed_at
 * @property bool $is_sample
 * @property string|null $email
 * @property Carbon|null $pin_locked_until
 * @property bool $pin_reset_required
 * @property Carbon|null $pin_changed_at
 * @property Carbon|null $pin_reset_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['email', 'account_kind'])]
#[Hidden(['phone_enc', 'phone_hash', 'frozen_phone_hash', 'pin_hash'])]
final class User extends Authenticatable
{
    // Every time column is timestamptz(6): keep the microseconds when writing.
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    // No "remember me" token column: a known device is proven by the Foundation trust token (decision 21).
    protected $rememberTokenName = '';

    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasUuids;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'phone_enc' => 'encrypted',
            'phone_hash' => Bytea::class,
            'frozen_phone_hash' => Bytea::class,
            'low_data_mode' => 'boolean',
            'large_text' => 'boolean',
            'ui_chosen' => PgArray::class,
            'two_factor_required' => 'boolean',
            'erased_at' => 'datetime',
            'consent_check_due' => 'boolean',
            'last_login_at' => 'datetime',
            'closed_at' => 'datetime',
            'is_sample' => 'boolean',
            'pin_locked_until' => 'datetime',
            'pin_reset_required' => 'boolean',
            'pin_changed_at' => 'datetime',
            'pin_reset_at' => 'datetime',
        ];
    }
}
