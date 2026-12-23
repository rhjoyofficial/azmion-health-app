<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The props contract of the WP-11 pages (resources/js/types/doctors-pages.d.ts), read for the wiring tests of the groups
 * (plan-WP-11 piece 1K-b). What is compared is written on PagesContract: the key sets, never the values. That a value is
 * masked or null for this reader is for a test of the group that sends it.
 */
final class DoctorsPagesContract
{
    private static ?PagesContract $reader = null;

    /** @return array<string, string> component name => page type name, as DoctorsPageComponents lists them */
    public static function components(): array
    {
        return array_map(fn (array $member): string => $member[1], self::reader()->membersOf('DoctorsPageComponents'));
    }

    /**
     * Every mismatch between $props and the page type of $component, one line each.
     *
     * @param  array<string, mixed>  $props
     * @return list<string>
     */
    public static function mismatches(string $component, array $props): array
    {
        return self::reader()->mismatches(self::components()[$component], $props);
    }

    /** Whether the page type of $component names $key itself (so a shared prop of that name is the page's own). */
    public static function declares(string $component, string $key): bool
    {
        return self::reader()->declares(self::components()[$component], $key);
    }

    /**
     * The same for one named type, such as the props of one tab.
     *
     * @param  array<string, mixed>  $props
     * @return list<string>
     */
    public static function typeMismatches(string $typeName, array $props): array
    {
        return self::reader()->mismatches($typeName, $props);
    }

    private static function reader(): PagesContract
    {
        return self::$reader ??= new PagesContract([
            'types/doctors-pages.d.ts', 'types/auth-pages.d.ts', 'kit/data/list-query.ts', 'kit/data/audit-trail.tsx',
        ]);
    }
}
