<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use Illuminate\Http\Request;

/**
 * The invitation code on its one way to the inviter's page (plan-WP-08 decision 14, review R9): a one-time session flash,
 * removed by the first page that shows it. Never a URL, a log or a shared prop; the page is rendered by AccountPages, with
 * encrypted history.
 */
final class IssuedCode
{
    public const string FAMILY = 'accounts.issued_code.family';

    public const string CAREGIVER = 'accounts.issued_code.caregiver';

    public static function put(Request $request, string $key, IssuedInvitation $issued): void
    {
        $request->session()->flash($key, $issued->code);
    }

    public static function take(Request $request, string $key): ?string
    {
        $code = $request->session()->pull($key);

        return is_string($code) ? $code : null;
    }
}
