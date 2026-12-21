<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The page props contract of the WP-09 admin pages, `resources/js/types/admin-pages.d.ts` (plan-WP-09 step 1, the
 * arbiter), with the two kit files it imports types from (`Paginated` in kit/data/list-query.ts, `AuditEntry` in
 * kit/data/audit-trail.tsx). `AdminPageComponents` maps each Inertia component name to its page type. The reader is
 * PagesContract: the key set of the page type and of every nested object type it spells out.
 */
final class AdminPagesContract
{
    private static ?PagesContract $reader = null;

    /** @return array<string, string> component name => page type name, as AdminPageComponents lists them */
    public static function components(): array
    {
        return array_map(fn (array $member): string => $member[1], self::reader()->membersOf('AdminPageComponents'));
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

    /** @param  array<string, mixed>  $props  for a test of the reader itself */
    public static function typeMismatches(string $typeName, array $props): array
    {
        return self::reader()->mismatches($typeName, $props);
    }

    private static function reader(): PagesContract
    {
        return self::$reader ??= new PagesContract(['types/admin-pages.d.ts', 'kit/data/list-query.ts', 'kit/data/audit-trail.tsx']);
    }
}
