<?php

declare(strict_types=1);

namespace App\Core\Auth\Defaults;

use App\Core\Auth\Contracts\AccountDisplayName;
use App\Models\User;

/**
 * The fallback display name (KindRoutedDisplayName uses it when no resolver names the account): the phone with only its last 3 digits shown (`*******678`, spec/03 8.6), or an empty
 * string when the account has no phone (the page shows its placeholder). Never the full number, never the email.
 */
final class MaskedPhoneName implements AccountDisplayName
{
    public function for(User $user): string
    {
        $phone = $user->phone_enc;

        return is_string($phone) && $phone !== '' ? self::mask($phone) : '';
    }

    /** `+8801712345678` -> `*******678`: seven stars and the last 3 digits, whatever the input length. */
    public static function mask(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone) ?? '';

        return str_repeat('*', 7).substr($digits, -3);
    }
}
