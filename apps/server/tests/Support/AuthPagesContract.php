<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * Reads the page props contract `resources/js/types/auth-pages.d.ts` (plan-WP-07 step 1, the arbiter of every WP-07
 * page) and compares a rendered Inertia page's props with it: the key set of the page type, and the key set of every
 * nested object type the contract spells out (inline `{ ... }`, a named type of the file, or an array of either).
 * A key marked `?` may be absent; every other key must be present; no key outside the type may appear.
 *
 * Only the TypeScript shapes this file uses are understood: `export type X = { ... };`, members separated by `;`,
 * unions with `| null`, arrays `T[]`, intersections `(A & { ... })[]`, and `Record<...>` (keys not checked).
 */
final class AuthPagesContract
{
    /** @var array<string, string>|null type name => object body */
    private static ?array $types = null;

    /**
     * Every mismatch between $props and the type $typeName, one line each ("actions: missing forgotPin").
     *
     * @param  array<string, mixed>  $props
     * @return list<string>
     */
    public static function mismatches(string $typeName, array $props): array
    {
        $types = self::types();
        if (! isset($types[$typeName])) {
            throw new RuntimeException("auth-pages.d.ts has no object type {$typeName}");
        }

        return self::compareObject($types[$typeName], $props, $typeName);
    }

    /** @return array<string, string> */
    private static function types(): array
    {
        if (self::$types !== null) {
            return self::$types;
        }
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/resources/js/types/auth-pages.d.ts');
        $source = (string) preg_replace('#/\*.*?\*/#s', '', $source);
        $source = (string) preg_replace('#//[^\n]*#', '', $source);

        $types = [];
        $offset = 0;
        while (preg_match('/export\s+type\s+(\w+)\s*=\s*\{/', $source, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $open = $match[0][1] + strlen($match[0][0]) - 1;
            $close = self::matching($source, $open);
            $types[$match[1][0]] = substr($source, $open + 1, $close - $open - 1);
            $offset = $close;
        }

        return self::$types = $types;
    }

    /** The index of the bracket that closes the one at $open. */
    private static function matching(string $text, int $open): int
    {
        $depth = 0;
        $length = strlen($text);
        for ($i = $open; $i < $length; $i++) {
            $char = $text[$i];
            if (in_array($char, ['{', '(', '[', '<'], true)) {
                $depth++;
            } elseif (in_array($char, ['}', ')', ']', '>'], true) && ! ($char === '>' && $i > 0 && $text[$i - 1] === '=')) {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        throw new RuntimeException('unbalanced brackets in auth-pages.d.ts');
    }

    /**
     * The members of an object body: name => [optional, type].
     *
     * @return array<string, array{0: bool, 1: string}>
     */
    private static function members(string $body): array
    {
        $members = [];
        $depth = 0;
        $current = '';
        foreach (str_split($body.';') as $char) {
            if (in_array($char, ['{', '(', '[', '<'], true)) {
                $depth++;
            } elseif (in_array($char, ['}', ')', ']', '>'], true)) {
                $depth--;
            }
            if ($char === ';' && $depth === 0) {
                if (preg_match('/^\s*(\w+)(\?)?\s*:(.*)$/s', $current, $m) === 1) {
                    $members[$m[1]] = [$m[2] === '?', trim($m[3])];
                }
                $current = '';

                continue;
            }
            $current .= $char;
        }

        return $members;
    }

    /**
     * @param  array<string, mixed>  $value
     * @return list<string>
     */
    private static function compareObject(string $body, array $value, string $path): array
    {
        $members = self::members($body);
        $problems = [];
        foreach ($members as $name => [$optional, $type]) {
            if (! array_key_exists($name, $value)) {
                if (! $optional) {
                    $problems[] = "{$path}: missing {$name}";
                }

                continue;
            }
            $problems = [...$problems, ...self::compareValue($type, $value[$name], "{$path}.{$name}")];
        }
        foreach (array_keys($value) as $name) {
            if (! isset($members[$name])) {
                $problems[] = "{$path}: extra {$name}";
            }
        }

        return $problems;
    }

    /** @return list<string> */
    private static function compareValue(string $type, mixed $value, string $path): array
    {
        if ($value === null) {
            return [];
        }
        $type = self::withoutNull($type);

        if (str_ends_with($type, '[]')) {
            if (! is_array($value) || ! array_is_list($value)) {
                return ["{$path}: not a list"];
            }
            $problems = [];
            foreach ($value as $i => $item) {
                $problems = [...$problems, ...self::compareValue(substr($type, 0, -2), $item, "{$path}[{$i}]")];
            }

            return $problems;
        }
        $body = self::objectBody($type);
        if ($body === null) {
            return [];
        }
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            return ["{$path}: not an object"];
        }

        /** @var array<string, mixed> $value */
        return self::compareObject($body, $value, $path);
    }

    /** The object body a type names (inline, a named type, an intersection of both), or null for a scalar or Record. */
    private static function objectBody(string $type): ?string
    {
        $type = trim($type);
        if (str_starts_with($type, '(') && self::matching($type, 0) === strlen($type) - 1) {
            $type = trim(substr($type, 1, -1));
        }
        $parts = self::topLevelSplit($type, '&');
        if (count($parts) > 1) {
            $bodies = array_map(fn (string $part): ?string => self::objectBody($part), $parts);

            return in_array(null, $bodies, true) ? null : implode(';', $bodies);
        }
        if (str_starts_with($type, '{') && self::matching($type, 0) === strlen($type) - 1) {
            return substr($type, 1, -1);
        }

        return self::types()[$type] ?? null;
    }

    private static function withoutNull(string $type): string
    {
        $parts = array_values(array_filter(self::topLevelSplit($type, '|'), fn (string $part): bool => $part !== 'null' && $part !== ''));

        return count($parts) === 1 ? $parts[0] : implode(' | ', $parts);
    }

    /** @return list<string> the parts of $type split on $separator outside brackets, trimmed */
    private static function topLevelSplit(string $type, string $separator): array
    {
        $parts = [];
        $depth = 0;
        $current = '';
        foreach (str_split($type) as $char) {
            if (in_array($char, ['{', '(', '[', '<'], true)) {
                $depth++;
            } elseif (in_array($char, ['}', ')', ']', '>'], true)) {
                $depth--;
            }
            if ($char === $separator && $depth === 0) {
                $parts[] = trim($current);
                $current = '';

                continue;
            }
            $current .= $char;
        }
        $parts[] = trim($current);

        return $parts;
    }
}
