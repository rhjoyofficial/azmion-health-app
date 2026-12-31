<?php

declare(strict_types=1);

namespace Tests\Support;

/** The contract of the helper of the patients, `resources/js/types/helper-pages.d.ts` (plan-WP-21). */
final class HelperPagesContract
{
    private static ?PagesContract $reader = null;

    /** @param  array<string, mixed>  $value @return list<string> every mismatch, one line each */
    public static function mismatches(string $typeName, array $value): array
    {
        self::$reader ??= new PagesContract(['types/helper-pages.d.ts', 'types/booking-pages.d.ts']);

        return self::$reader->mismatches($typeName, $value);
    }
}
