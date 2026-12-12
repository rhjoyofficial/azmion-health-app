<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database\Casts\Bytea;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\RoutesNotifications;
use Illuminate\Support\Carbon;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * Every login (spec/02 users, M01): patient, family adult, caregiver, doctor, partner user, staff. One login = one
 * account kind (RT-17). Stays in App\Models until WP-07 moves it to Modules/Accounts with the new sign-in
 * (plan-WP-03 decision 6); the starter-kit columns below (name, password, two_factor_*, ...) leave then too.
 *
 * Laravel's Notifiable is not used: its notifications() relation points at Laravel's own table shape, and ours is
 * the Core kit's (WP-02 departure 14). RoutesNotifications keeps notify() for the starter kit's emails.
 *
 * @property string $id
 * @property string $account_kind patient|doctor|partner|staff
 * @property string|null $phone_enc E.164 phone, encrypted
 * @property string|null $phone_hash blind index (BlindIndex::PHONE), raw bytes
 * @property string|null $pin_hash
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
 * @property string|null $name
 * @property string|null $email
 * @property Carbon|null $email_verified_at
 * @property string|null $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password', 'account_kind'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'phone_enc', 'phone_hash', 'pin_hash'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    // Every time column is timestamptz(6): keep the microseconds when writing.
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasUuids, PasskeyAuthenticatable, RoutesNotifications, TwoFactorAuthenticatable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'phone_enc' => 'encrypted',
            'phone_hash' => Bytea::class,
            'low_data_mode' => 'boolean',
            'large_text' => 'boolean',
            'two_factor_required' => 'boolean',
            'erased_at' => 'datetime',
            'consent_check_due' => 'boolean',
            'last_login_at' => 'datetime',
            'closed_at' => 'datetime',
            'is_sample' => 'boolean',
        ];
    }
}
