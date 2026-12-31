<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The page props contract of the vault pages, `resources/js/types/vault-pages.d.ts` (plan-WP-18 decision 60, the
 * arbiter), with the files it imports types from (`AccountStepUp` in types/accounts-pages.d.ts, `AuthProblem` in
 * types/auth-pages.d.ts, `HelpNow` in types/booking-pages.d.ts, `CursorMeta` in kit/data/list-query.ts). `VaultPageComponents` maps each Inertia component name
 * to its page type.
 *
 * The page tests of the vault call mismatchesFor(), which knows the viewer: the group `own` must be there for the own
 * side, and its KEY must not exist for anybody else. The reader is PagesContract in its strict form: a null where the
 * type allows none, and an object where the type names a plain value, are mismatches too.
 */
final class VaultPagesContract
{
    /** The page types, under resources/js. */
    public const string FILE = 'types/vault-pages.d.ts';

    /** @var list<string> the files the reader reads, under resources/js: the page types first, then what they import */
    public const array FILES = [self::FILE, 'types/accounts-pages.d.ts', 'types/auth-pages.d.ts', 'types/booking-pages.d.ts', 'kit/data/list-query.ts'];

    /** Pages that exist for the own side only: every other reader gets a 404 and no props. */
    public const array OWN_SIDE_PAGES = ['patient/vault/shares', 'patient/vault/share-new'];

    /**
     * The one order of each list that has a cursor, as ListQuery writes it ("-" = newest first), always followed by the id.
     * The cursor holds the value of the last row in plain text and stands in an address, so it is a day or a time and
     * never a name or a title (trap 16). The API lists have the same order.
     */
    public const array ORDER = [
        'patient/vault/index' => '-occurred_on',
        'patient/vault/timeline' => '-occurred_at',
        'patient/vault/share-new' => '-occurred_on',
        'patient/vault/value-history' => '-observed_at',
        'console/shared-records/index' => 'ends_at',
        'console/shared-records/person' => '-occurred_on',
    ];

    private static ?PagesContract $reader = null;

    /** @return array<string, string> component name => page type name, as VaultPageComponents lists them */
    public static function components(): array
    {
        return array_map(fn (array $member): string => $member[1], self::reader()->membersOf('VaultPageComponents'));
    }

    /**
     * Every mismatch between $props and the page type of $component for this viewer, one line each.
     *
     * @param  array<string, mixed>  $props
     * @param  bool  $ownSide  the viewer is the person or a manager of their family; never for a doctor
     * @return list<string>
     */
    public static function mismatchesFor(string $component, array $props, bool $ownSide): array
    {
        $type = self::components()[$component];
        $problems = self::typeMismatches($type, $props);
        if (str_starts_with($component, 'console/')) {
            return $ownSide ? [...$problems, "{$type}: a page of the console has no own side"] : $problems;
        }
        if (! $ownSide && in_array($component, self::OWN_SIDE_PAGES, true)) {
            $problems[] = "{$type}: this page is a 404 for everybody but the own side";
        }
        if (self::reader()->declares($type, 'own') && $ownSide !== array_key_exists('own', $props)) {
            $problems[] = $ownSide ? "{$type}: the own side misses own" : "{$type}: own must be absent for this viewer";
        }

        return $problems;
    }

    /**
     * The same for one named type: a JSON answer of a vault route. Any text that looks like a phone number, masked or not,
     * is a mismatch: a name that falls back to the masked phone must not reach a page. One field of one answer is there to
     * hold a number: the one the doctor who has an alert asked for (plan-WP-18 decision 38).
     *
     * @param  array<string, mixed>  $props
     * @return list<string>
     */
    public static function typeMismatches(string $typeName, array $props): array
    {
        $problems = self::reader()->mismatches($typeName, $props);
        array_walk_recursive($props, function (mixed $value, int|string $key) use (&$problems, $typeName): void {
            // The random parts of an address can look like anything.
            $text = is_string($value) ? (string) preg_replace('/signature=\w+|[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}/i', '', $value) : '';
            if (preg_match('/\*{3,}\d|(?<!\d)(?:\+?88)?01[3-9]\d{8}(?!\d)/', $text) === 1 && [$typeName, $key] !== ['DutyAlertNumber', 'number']) {
                $problems[] = "{$typeName}: {$key} holds a phone number";
            }
        });

        return $problems;
    }

    /**
     * What is wrong with the cursor of a list (`meta.next_cursor`): another order than ORDER, more than the sort value and
     * the id, or a value that is no day and no time.
     *
     * @return list<string>
     */
    public static function cursorMismatches(string $component, string $cursor): array
    {
        $data = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true);
        if (! is_array($data)) {
            return ["{$component}: the cursor cannot be read"];
        }
        $problems = [];
        if (array_diff(array_keys($data), ['s', 'v', 'id']) !== []) {
            $problems[] = "{$component}: the cursor holds more than its order, one value and an id";
        }
        if (($data['s'] ?? null) !== self::ORDER[$component]) {
            $problems[] = "{$component}: ordered by ".json_encode($data['s'] ?? null).', not by '.self::ORDER[$component];
        }
        if (preg_match('/^\d{4}-\d\d-\d\d([ T][\d:.]+(Z|[+-][\d:]+)?)?$/', (string) ($data['v'] ?? '')) !== 1) {
            $problems[] = "{$component}: the cursor holds a value that is no day and no time";
        }

        return $problems;
    }

    /**
     * The members of a type, in the order written, each with its type text on one line; one that may be absent ends in `?`.
     *
     * @return array<string, string> name => type text
     */
    public static function fields(string $typeName): array
    {
        $fields = [];
        foreach (self::reader()->membersOf($typeName) as $name => [$optional, $type]) {
            $text = trim((string) preg_replace('/\s+/', ' ', $type), ' |');
            $fields[$name.($optional ? '?' : '')] = (string) preg_replace(['/\(\s*\|?\s*/', '/\s+\)/'], ['(', ')'], $text);
        }

        return $fields;
    }

    /** @return list<string> the object types the page file itself declares, without the map of components */
    public static function types(): array
    {
        preg_match_all('/^export type (\w+)(?:<\w+>)? = \{/m', self::source(), $found);

        return array_values(array_diff($found[1], ['VaultPageComponents']));
    }

    /**
     * The exported names of a page file that no table of fields could hold: neither an object nor a list of quoted words. A
     * union or an intersection of objects would be read as a plain value, and its fields never seen.
     *
     * @return list<string>
     */
    public static function unreadableTypes(string $source): array
    {
        $source = (string) preg_replace(['#/\*.*?\*/#s', '#^\s*//[^\n]*#m'], '', $source);
        preg_match_all('/^\s*export\s+(?!type\b)(\w+\s+\w+)/m', $source, $others);
        $wrong = $others[1];
        preg_match_all('/^\s*export\s+type\s+(\w+)(<\w+>)?\s*=\s*(.*?)(?=^\s*export\s|\z)/ms', $source, $found, PREG_SET_ORDER);
        foreach ($found as [, $name, , $body]) {
            $words = preg_match("/^\\|?\\s*'[\\w\\/]+'(\\s*\\|\\s*'[\\w\\/]+')*\\s*;\\s*$/", $body) === 1;
            // One object and nothing after it: the closing brace of the first line's type ends the statement.
            $object = preg_match('/^(\{(?:[^{}]|(?1))*\});\s*$/s', $body) === 1;
            if (! $words && ! $object) {
                $wrong[] = $name;
            }
        }

        return $wrong;
    }

    /** The page file as written, comments included. */
    public static function source(): string
    {
        return (string) file_get_contents(resource_path('js/'.self::FILE));
    }

    private static function reader(): PagesContract
    {
        return self::$reader ??= new PagesContract(self::FILES, strict: true);
    }
}
