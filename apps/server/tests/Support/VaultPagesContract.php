<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The page props contract of the vault pages, `resources/js/types/vault-pages.d.ts` (plan-WP-18 decision 60, the
 * arbiter), with the files it imports types from (`AccountStepUp` in types/accounts-pages.d.ts, `AuthProblem` and
 * `SecondStepMethod` in types/auth-pages.d.ts, `Paginated` in kit/data/list-query.ts). `VaultPageComponents` maps each
 * Inertia component name to its page type. The reader is PagesContract, as for AccountsPagesContract.
 */
final class VaultPagesContract
{
    /** The page types, under resources/js. */
    public const string FILE = 'types/vault-pages.d.ts';

    /** @var list<string> the files the reader reads, under resources/js: the page types first, then what they import */
    public const array FILES = [self::FILE, 'types/accounts-pages.d.ts', 'types/auth-pages.d.ts', 'kit/data/list-query.ts'];

    private static ?PagesContract $reader = null;

    /** @return array<string, string> component name => page type name, as VaultPageComponents lists them */
    public static function components(): array
    {
        return array_map(fn (array $member): string => $member[1], self::reader()->membersOf('VaultPageComponents'));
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
     * The same for one named type: a JSON answer of a vault route, or a test of the reader itself.
     *
     * @param  array<string, mixed>  $props
     * @return list<string>
     */
    public static function typeMismatches(string $typeName, array $props): array
    {
        return self::reader()->mismatches($typeName, $props);
    }

    /**
     * The members of a type, in the order written; one that may be absent ends in `?`.
     *
     * @return array<string, string> name => type text
     */
    public static function fields(string $typeName): array
    {
        $fields = [];
        foreach (self::reader()->membersOf($typeName) as $name => [$optional, $type]) {
            $fields[$name.($optional ? '?' : '')] = $type;
        }

        return $fields;
    }

    /** @return list<string> the object types the page file itself declares, without the map of components */
    public static function types(): array
    {
        preg_match_all('/^export type (\w+) = \{/m', self::source(), $found);

        return array_values(array_diff($found[1], ['VaultPageComponents']));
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
