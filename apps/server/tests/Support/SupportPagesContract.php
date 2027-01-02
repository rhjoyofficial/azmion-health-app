<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The props contracts of support and complaints (resources/js/types/support-pages.d.ts), read for the tests of the controllers
 * (plan-WP-15, 15b). What is compared is written on PagesContract: the key sets, never the values.
 */
final class SupportPagesContract
{
    private static ?PagesContract $reader = null;

    /** @return list<string> */
    public static function components(): array
    {
        return array_keys(self::members());
    }

    /**
     * Every mismatch between $props and the page type of $component, one line each.
     *
     * @param  array<string, mixed>  $props
     * @return list<string>
     */
    public static function mismatches(string $component, array $props): array
    {
        return self::reader()->mismatches(self::members()[$component][1], $props);
    }

    /** @return array<string, array<int, mixed>> */
    private static function members(): array
    {
        return [...self::reader()->membersOf('SupportPageComponents'), ...self::reader()->membersOf('ReviewPageComponents')];
    }

    private static function reader(): PagesContract
    {
        return self::$reader ??= new PagesContract(['types/support-pages.d.ts', 'types/complaint-pages.d.ts', 'types/review-pages.d.ts', 'types/booking-pages.d.ts', 'kit/data/list-query.ts']);
    }
}
