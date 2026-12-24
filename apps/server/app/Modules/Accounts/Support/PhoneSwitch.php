<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Models\User;

/**
 * The one place that puts an account on another phone number: the move with both codes (ConfirmPhoneChange) and the move
 * support checked (ApproveSupportNumberMove, plan-WP-08 decision 37). The caller holds the account's row lock and has
 * decided that the move may happen; users_phone_hash_kind_unique refuses a number that was taken at the same moment.
 */
final class PhoneSwitch
{
    /** Does no account of this kind hold the number? */
    public function isFree(string $phoneHash, string $accountKind): bool
    {
        return ! User::query()->where('phone_hash', Bytea::literal($phoneHash))->where('account_kind', $accountKind)->exists();
    }

    /** @param  string  $new  E.164 */
    public function to(User $user, string $new): void
    {
        $user->forceFill(['phone_enc' => $new, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $new)])->save();
    }
}
