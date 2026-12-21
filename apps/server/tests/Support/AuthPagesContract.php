<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Reads the page props contract `resources/js/types/auth-pages.d.ts` (plan-WP-07 step 1, the arbiter of every WP-07
 * page) and compares a rendered Inertia page's props with it: the key set of the page type, and the key set of every
 * nested object type the contract spells out (inline `{ ... }`, a named type of the file, or an array of either).
 * A key marked `?` may be absent; every other key must be present; no key outside the type may appear.
 *
 * The reader itself is PagesContract (shared with the WP-09 admin pages since plan-WP-09 step 4, same rules).
 */
final class AuthPagesContract
{
    private static ?PagesContract $reader = null;

    /**
     * Every mismatch between $props and the type $typeName, one line each ("actions: missing forgotPin").
     *
     * @param  array<string, mixed>  $props
     * @return list<string>
     */
    public static function mismatches(string $typeName, array $props): array
    {
        return self::reader()->mismatches($typeName, $props);
    }

    /** Whether the page type $typeName has the member $key (a page prop that may share a name with a shared prop). */
    public static function declares(string $typeName, string $key): bool
    {
        return self::reader()->declares($typeName, $key);
    }

    private static function reader(): PagesContract
    {
        return self::$reader ??= new PagesContract(['types/auth-pages.d.ts']);
    }
}
