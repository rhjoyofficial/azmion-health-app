<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Auth\Contracts\SignInGates;
use App\Core\Database\Casts\Bytea;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use Illuminate\Support\Facades\DB;

/**
 * Accounts' answers to the sign-in flow (plan-WP-07 R9, decisions 33, 36, 38, R25): consent is current when no newer
 * required sign-up document waits; a phone may open a new patient account when no patient account holds it (a closed
 * one still does) and no completed phone move freed it within `accounts.number_reuse_block_days`.
 */
final class AccountsSignInGates implements SignInGates
{
    public function __construct(
        private readonly ConsentStatus $consent,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    public function consentIsCurrent(User $user): bool
    {
        return $this->consent->isCurrent($user);
    }

    public function mayRegister(string $phoneHash): bool
    {
        if (DB::table('users')->where('phone_hash', Bytea::literal($phoneHash))->where('account_kind', 'patient')->exists()) {
            return false;
        }
        $since = $this->clock->now()->subDays($this->settings->int('accounts.number_reuse_block_days'));

        return ! DB::table('phone_change_requests')->where('old_phone_hash', Bytea::literal($phoneHash))
            ->where('status', 'completed')->where('completed_at', '>', $since->format('Y-m-d H:i:s.uP'))->exists();
    }
}
