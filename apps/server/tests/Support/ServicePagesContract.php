<?php

declare(strict_types=1);

namespace Tests\Support;

/** The page props contract of WP-22, `resources/js/types/service-pages.d.ts`: `ServicePageComponents` maps each Inertia component name to its page type. */
final class ServicePagesContract
{
    /** @var list<string> the page types first, then what they import */
    public const array FILES = ['types/service-pages.d.ts', 'types/vault-pages.d.ts', 'types/accounts-pages.d.ts', 'types/auth-pages.d.ts', 'types/payment-pages.d.ts', 'kit/data/list-query.ts'];

    private static ?PagesContract $reader = null;

    /** @return array<string, string> component name => page type name */
    public static function components(): array
    {
        return array_map(static fn (array $member): string => $member[1], self::reader()->membersOf('ServicePageComponents'));
    }

    /**
     * @param  array<string, mixed>  $props
     * @return list<string>
     */
    public static function mismatches(string $component, array $props): array
    {
        return self::reader()->mismatches(self::components()[$component], $props);
    }

    private static function reader(): PagesContract
    {
        return self::$reader ??= new PagesContract(self::FILES, strict: true);
    }
}
