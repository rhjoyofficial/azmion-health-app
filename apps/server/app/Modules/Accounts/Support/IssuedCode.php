<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use Illuminate\Http\Request;

/**
 * The invitation code on its one way to the inviter's page (plan-WP-08 decision 14, review R9): a one-time session flash,
 * removed by the first page that shows it, kept with the group or person it was sent for so that no other page of the same
 * kind shows it (review RW8A-SEC, L15). Never a URL, a log or a shared prop; the page is rendered by AccountPages, with
 * encrypted history.
 */
final class IssuedCode
{
    public const string FAMILY = 'accounts.issued_code.family';

    public const string CAREGIVER = 'accounts.issued_code.caregiver';

    public static function put(Request $request, string $key, IssuedInvitation $issued): void
    {
        $request->session()->flash($key, ['target' => $issued->invitation->family_group_id ?? $issued->invitation->person_id, 'code' => $issued->code]);
    }

    /** @param  string|null  $target  the group or person of the page: another one's page shows nothing and leaves the code for its own */
    public static function take(Request $request, string $key, ?string $target): ?string
    {
        $issued = $request->session()->get($key);
        if (! is_array($issued)) {
            return null;
        }
        if ($target === null || ($issued['target'] ?? null) !== $target) {
            $request->session()->keep([$key]);

            return null;
        }
        $request->session()->forget($key);

        return is_string($issued['code'] ?? null) ? $issued['code'] : null;
    }
}
