<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The page props contract of WP-12a, `resources/js/types/booking-pages.d.ts` (plan-WP-12, step 1), and the field lists of the
 * API answers in the same file (`Api...`). `BookingPageComponents` maps each Inertia component name to its page type.
 *
 * The page tests of the groups call mismatchesFor(), which knows the viewer: the group `own` must be there for the patient's
 * side, and its KEY must not exist for a reader.
 */
final class BookingPagesContract
{
    /** The page types, under resources/js. */
    public const string FILE = 'types/booking-pages.d.ts';

    /** @var list<string> the page types first, then what they import */
    public const array FILES = [self::FILE, 'types/queue-pages.d.ts', 'kit/display/doctor-card.tsx', 'kit/data/list-query.ts'];

    private static ?PagesContract $reader = null;

    /** @return array<string, string> component name => page type name */
    public static function components(): array
    {
        return array_map(fn (array $member): string => $member[1], self::reader()->membersOf('BookingPageComponents'));
    }

    /**
     * Every mismatch between $props and the page type of $component for this viewer, one line each.
     *
     * @param  array<string, mixed>  $props
     * @param  bool  $side  the viewer acts for the person; false for somebody with a share. No other page has the difference.
     * @return list<string>
     */
    public static function mismatchesFor(string $component, array $props, bool $side = true): array
    {
        $type = self::components()[$component];
        $problems = self::typeMismatches($type, $props);
        if (self::reader()->declares($type, 'own') && $side !== array_key_exists('own', $props)) {
            $problems[] = $side ? "{$type}: the side misses own" : "{$type}: own must be absent for a reader";
        }

        return $problems;
    }

    /**
     * The same for one named type: a part of a page, or an answer of the API.
     *
     * @param  array<string, mixed>  $value
     * @return list<string>
     */
    public static function typeMismatches(string $typeName, array $value): array
    {
        return self::reader()->mismatches($typeName, $value);
    }

    /**
     * The members of a type, in the order written, each with its type text; one that may be absent ends in `?`.
     *
     * @return array<string, string>
     */
    public static function fields(string $typeName): array
    {
        $fields = [];
        foreach (self::reader()->membersOf($typeName) as $name => [$optional, $type]) {
            $fields[$name.($optional ? '?' : '')] = trim((string) preg_replace('/\s+/', ' ', $type), ' |');
        }

        return $fields;
    }

    /** The page file as written, comments included. */
    public static function source(): string
    {
        return (string) file_get_contents(resource_path('js/'.self::FILE));
    }

    private static function reader(): PagesContract
    {
        return self::$reader ??= new PagesContract(self::FILES);
    }
}
