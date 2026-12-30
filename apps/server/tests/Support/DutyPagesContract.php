<?php

declare(strict_types=1);

namespace Tests\Support;

/** The props contract of the duty desk (WP-12b group G), `resources/js/types/queue-pages.d.ts`: types that are named, no list of components. */
final class DutyPagesContract
{
    private static ?PagesContract $reader = null;

    /**
     * Every mismatch between $props and one named type of the file, one line each.
     *
     * @param  array<string, mixed>  $props
     * @return list<string>
     */
    public static function mismatches(string $typeName, array $props): array
    {
        return self::reader()->mismatches($typeName, $props);
    }

    /**
     * The props of a page that belong to it, without what the whole site shares.
     *
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>
     */
    public static function own(string $typeName, array $props): array
    {
        return array_intersect_key($props, self::reader()->membersOf($typeName));
    }

    private static function reader(): PagesContract
    {
        return self::$reader ??= new PagesContract(['types/queue-pages.d.ts', 'types/booking-pages.d.ts', 'kit/data/list-query.ts'], strict: true);
    }
}
