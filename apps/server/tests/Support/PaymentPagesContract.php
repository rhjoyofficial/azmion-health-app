<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The page props contract of WP-13a, `resources/js/types/payment-pages.d.ts` (plan-WP-13, step 1), and the answers of its API.
 * `PaymentPageComponents` maps each Inertia component name to its page type. The page tests of the groups call mismatches().
 */
final class PaymentPagesContract
{
    /** @var list<string> the page types first, then what they import */
    public const array FILES = ['types/payment-pages.d.ts', 'types/payout-pages.d.ts', 'types/accounts-pages.d.ts', 'types/auth-pages.d.ts', 'kit/data/list-query.ts'];

    private static ?PagesContract $reader = null;

    /** @return array<string, string> component name => page type name */
    public static function components(): array
    {
        return array_map(static fn (array $member): string => $member[1], self::reader()->membersOf('PaymentPageComponents'));
    }

    /** Whether the page type of $component names $key itself (so a shared prop of that name is the page's own). A page of another part is not listed here: no. */
    public static function declares(string $component, string $key): bool
    {
        $type = self::components()[$component] ?? null;

        return $type !== null && self::reader()->declares($type, $key);
    }

    /**
     * Every mismatch between $props and the page type of $component, one line each.
     *
     * @param  array<string, mixed>  $props
     * @return list<string>
     */
    public static function mismatches(string $component, array $props): array
    {
        return self::typeMismatches(self::components()[$component], $props);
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

    private static function reader(): PagesContract
    {
        return self::$reader ??= new PagesContract(self::FILES, strict: true);
    }
}
