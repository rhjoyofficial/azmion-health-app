<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The page props contract of the WP-08 patient and website pages, `resources/js/types/accounts-pages.d.ts`
 * (plan-WP-08 step 1, the arbiter), with the files it imports types from (`AuthProblem`, `ConsentDocument` and
 * `SecondStepMethod` in types/auth-pages.d.ts, `Paginated` in kit/data/list-query.ts). `AccountsPageComponents` maps
 * each Inertia component name to its page type. The reader is PagesContract: the key set of the page type and of
 * every nested object type it spells out. The WP-08 admin pages are in AdminPagesContract (admin-pages.d.ts).
 */
final class AccountsPagesContract
{
    /** @var list<string> the files the reader reads, under resources/js: the page types first, then what they import */
    public const FILES = ['types/accounts-pages.d.ts', 'types/auth-pages.d.ts', 'kit/data/list-query.ts'];

    private static ?PagesContract $reader = null;

    /** @return array<string, string> component name => page type name, as AccountsPageComponents lists them */
    public static function components(): array
    {
        return array_map(fn (array $member): string => $member[1], self::reader()->membersOf('AccountsPageComponents'));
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

    /** Whether the page type of $component names $key itself (so a shared prop of that name is the page's own). An admin page is not listed here: no. */
    public static function declares(string $component, string $key): bool
    {
        $type = self::components()[$component] ?? null;

        return $type !== null && self::reader()->declares($type, $key);
    }

    /**
     * @param  array<string, mixed>  $props  for a test of the reader itself
     * @return list<string>
     */
    public static function typeMismatches(string $typeName, array $props): array
    {
        return self::reader()->mismatches($typeName, $props);
    }

    private static function reader(): PagesContract
    {
        return self::$reader ??= new PagesContract(self::FILES);
    }
}
