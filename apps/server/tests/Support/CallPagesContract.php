<?php

declare(strict_types=1);

namespace Tests\Support;

/** The contract of the pages of a call and of the answers of its addresses, `resources/js/types/calls-pages.d.ts` (plan-WP-16, step 1). */
final class CallPagesContract
{
    /** @var list<string> */
    public const array FILES = ['types/calls-pages.d.ts'];

    private static ?PagesContract $reader = null;

    /** @param  array<string, mixed>  $value @return list<string> every mismatch, one line each */
    public static function mismatches(string $typeName, array $value): array
    {
        return self::reader()->mismatches($typeName, $value);
    }

    /** @return array<string, string> component name => page type name */
    public static function components(): array
    {
        return array_map(fn (array $member): string => $member[1], self::reader()->membersOf('CallPageComponents'));
    }

    /** What the page was given, without what the whole site shares. @return array<string, mixed> */
    public static function props(string $url): array
    {
        $page = json_decode((string) json_encode(OfficeFixtures::visit($url)->assertOk()->viewData('page')), true);

        return array_intersect_key($page['props'], self::reader()->membersOf(self::components()[$page['component']]));
    }

    private static function reader(): PagesContract
    {
        return self::$reader ??= new PagesContract(self::FILES);
    }
}
