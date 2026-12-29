<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * Reads page props contracts written in TypeScript (the `.d.ts` files under resources/js/types and the kit files they
 * import types from) and compares a rendered Inertia page's props with one type: the key set of the page type, and
 * the key set of every nested object type the contract spells out (inline `{ ... }`, a named type of the files, an
 * array of either, an intersection, a generic type such as `Paginated<Row>`, or `Pick<Type, 'a' | 'b'>`).
 * A key marked `?` may be absent; every other key must be present; no key outside the type may appear.
 *
 * Only the TypeScript shapes these files use are understood: `export type X = { ... };` (with type parameters
 * `X<T>`), members separated by `;`, unions with `| null`, arrays `T[]`, intersections `(A & { ... })[]`, `Pick`,
 * and `Record<...>` / `Partial<...>` (keys not checked). A union of two object types is not checked either.
 *
 * `strict` (VaultPagesContract) also refuses a null where the type names none, and a value that is not the plain value the
 * type names: without it both pass unseen.
 *
 * Shared by AuthPagesContract (plan-WP-07, auth-pages.d.ts) and AdminPagesContract (plan-WP-09, admin-pages.d.ts).
 */
final class PagesContract
{
    /** @var array<string, array{params: list<string>, body: string}>|null type name => its parameters and object body */
    private ?array $types = null;

    /** @param  list<string>  $files  paths under resources/js; the first holds the page types, the rest what it imports */
    public function __construct(private readonly array $files, private readonly bool $strict = false) {}

    /**
     * Every mismatch between $props and the type $typeName, one line each ("Page.actions: missing back").
     *
     * @param  array<string, mixed>  $props
     * @return list<string>
     */
    public function mismatches(string $typeName, array $props): array
    {
        return $this->compareObject($this->bodyOf($typeName), $props, $typeName);
    }

    /** Whether the type $typeName has the member $key (optional or not). */
    public function declares(string $typeName, string $key): bool
    {
        return array_key_exists($key, $this->members($this->bodyOf($typeName)));
    }

    /**
     * The members of a named object type, in the order written: name => [optional, type text].
     *
     * @return array<string, array{0: bool, 1: string}>
     */
    public function membersOf(string $typeName): array
    {
        return $this->members($this->bodyOf($typeName));
    }

    /** Whether the files hold an object type of this name. */
    public function names(string $typeName): bool
    {
        return isset($this->types()[$typeName]);
    }

    /**
     * Every value of $props the reader does not look inside, for a caller that holds the values too: where it stands, the
     * parts of its type (`string | null` has two), and what was sent. A key the type does not name is not here: mismatches() has it.
     *
     * @param  array<string, mixed>  $props
     * @return list<array{0: string, 1: list<string>, 2: mixed}>
     */
    public function leaves(string $typeName, array $props): array
    {
        return $this->leavesOfObject($this->bodyOf($typeName), $props, $typeName);
    }

    /**
     * @param  array<string, mixed>  $value
     * @return list<array{0: string, 1: list<string>, 2: mixed}>
     */
    private function leavesOfObject(string $body, array $value, string $path): array
    {
        $leaves = [];
        foreach ($this->members($body) as $name => [, $type]) {
            if (array_key_exists($name, $value)) {
                $leaves = [...$leaves, ...$this->leavesOf($type, $value[$name], "{$path}.{$name}")];
            }
        }

        return $leaves;
    }

    /** @return list<array{0: string, 1: list<string>, 2: mixed}> */
    private function leavesOf(string $type, mixed $value, string $path): array
    {
        $plain = $this->withoutNull($type);
        if (is_array($value) && array_is_list($value) && str_ends_with($plain, '[]')) {
            $leaves = [];
            foreach ($value as $i => $item) {
                $leaves = [...$leaves, ...$this->leavesOf(substr($plain, 0, -2), $item, "{$path}[{$i}]")];
            }

            return $leaves;
        }
        $body = is_array($value) ? $this->objectBody($plain) : null;
        if ($body === null) {
            $type = trim($type);
            $inBrackets = str_starts_with($type, '(') && $this->matching($type, 0) === strlen($type) - 1;

            return [[$path, $this->topLevelSplit($inBrackets ? substr($type, 1, -1) : $type, '|'), $value]];
        }

        /** @var array<string, mixed> $value */
        return $this->leavesOfObject($body, $value, $path);
    }

    private function bodyOf(string $typeName): string
    {
        $types = $this->types();
        if (! isset($types[$typeName])) {
            throw new RuntimeException("{$this->files[0]} has no object type {$typeName}");
        }

        return $types[$typeName]['body'];
    }

    /** @return array<string, array{params: list<string>, body: string}> */
    private function types(): array
    {
        if ($this->types !== null) {
            return $this->types;
        }

        $types = [];
        foreach ($this->files as $file) {
            $source = (string) file_get_contents(dirname(__DIR__, 2).'/resources/js/'.$file);
            $source = (string) preg_replace('#/\*.*?\*/#s', '', $source);
            $source = (string) preg_replace('#(?<![:\'"])//[^\n]*#', '', $source);

            $offset = 0;
            while (preg_match('/export\s+type\s+(\w+)(?:<([\w\s,]+)>)?\s*=\s*\{/', $source, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
                $open = $match[0][1] + strlen($match[0][0]) - 1;
                $close = $this->matching($source, $open);
                $params = isset($match[2]) && $match[2][1] >= 0 ? array_map('trim', explode(',', $match[2][0])) : [];
                // The page file wins over a kit file that names a type the same way.
                $types[$match[1][0]] ??= ['params' => $params, 'body' => substr($source, $open + 1, $close - $open - 1)];
                $offset = $close;
            }
        }

        return $this->types = $types;
    }

    /** The index of the bracket that closes the one at $open. */
    private function matching(string $text, int $open): int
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

        throw new RuntimeException("unbalanced brackets in {$this->files[0]}");
    }

    /**
     * The members of an object body: name => [optional, type].
     *
     * @return array<string, array{0: bool, 1: string}>
     */
    private function members(string $body): array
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
                // A plain name, or a quoted one (a map of page component names such as 'admin/history').
                // `x: T | undefined` may be absent too: JSON has no undefined, so the server leaves the key out.
                if (preg_match("/^\s*(?:'([^']+)'|(\w+))(\?)?\s*:(.*)$/s", $current, $m) === 1) {
                    $type = trim($m[4]);
                    $members[$m[1] !== '' ? $m[1] : $m[2]] = [$m[3] === '?' || in_array('undefined', $this->topLevelSplit($type, '|'), true), $type];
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
    private function compareObject(string $body, array $value, string $path): array
    {
        $members = $this->members($body);
        $problems = [];
        foreach ($members as $name => [$optional, $type]) {
            if (! array_key_exists($name, $value)) {
                if (! $optional) {
                    $problems[] = "{$path}: missing {$name}";
                }

                continue;
            }
            $problems = [...$problems, ...$this->compareValue($type, $value[$name], "{$path}.{$name}")];
        }
        foreach (array_keys($value) as $name) {
            if (! isset($members[$name])) {
                $problems[] = "{$path}: extra {$name}";
            }
        }

        return $problems;
    }

    /** @return list<string> */
    private function compareValue(string $type, mixed $value, string $path): array
    {
        if ($value === null) {
            $allowed = array_intersect(['null', 'undefined'], $this->topLevelSplit($this->unwrapped($type), '|')) !== [];

            return $this->strict && ! $allowed ? ["{$path}: null"] : [];
        }
        $type = $this->withoutNull($this->strict ? $this->unwrapped($type) : $type);

        if (str_ends_with($type, '[]')) {
            if (! is_array($value) || ! array_is_list($value)) {
                return ["{$path}: not a list"];
            }
            $problems = [];
            foreach ($value as $i => $item) {
                $problems = [...$problems, ...$this->compareValue(substr($type, 0, -2), $item, "{$path}[{$i}]")];
            }

            return $problems;
        }
        $body = $this->objectBody($type);
        if ($body === null) {
            return $this->strict && ! $this->isPlain($type, $value) ? ["{$path}: not {$type}"] : [];
        }
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            return ["{$path}: not an object"];
        }

        /** @var array<string, mixed> $value */
        return $this->compareObject($body, $value, $path);
    }

    /** Whether $value is the plain value $type names; a named type that is no object is a list of words. */
    private function isPlain(string $type, mixed $value): bool
    {
        return match (true) {
            $type === 'string' => is_string($value),
            $type === 'number' => is_int($value) || is_float($value),
            $type === 'boolean' => is_bool($value),
            $type === 'true' => $value === true,
            str_contains($type, "'") => is_string($value) && in_array("'{$value}'", $this->topLevelSplit($type, '|'), true),
            default => preg_match('/^\w+$/', $type) === 1 && is_string($value),
        };
    }

    /** A type without the brackets around all of it: `(A | null)`. */
    private function unwrapped(string $type): string
    {
        $type = trim($type);

        return str_starts_with($type, '(') && $this->matching($type, 0) === strlen($type) - 1 ? trim(substr($type, 1, -1)) : $type;
    }

    /**
     * The object body a type names (inline, a named type, a generic type with its arguments put in, `Pick`, an
     * intersection of these), or null for a scalar, a union of objects, `Record` or `Partial`.
     */
    private function objectBody(string $type): ?string
    {
        $type = trim($type);
        if (str_starts_with($type, '(') && $this->matching($type, 0) === strlen($type) - 1) {
            $type = trim(substr($type, 1, -1));
        }
        $parts = $this->topLevelSplit($type, '&');
        if (count($parts) > 1) {
            $bodies = array_map(fn (string $part): ?string => $this->objectBody($part), $parts);

            return in_array(null, $bodies, true) ? null : implode(';', $bodies);
        }
        if (str_starts_with($type, '{') && $this->matching($type, 0) === strlen($type) - 1) {
            return substr($type, 1, -1);
        }
        if (preg_match('/^(\w+)<(.*)>$/s', $type, $generic) === 1) {
            return $this->genericBody($generic[1], $this->topLevelSplit($generic[2], ','));
        }

        return isset($this->types()[$type]) && $this->types()[$type]['params'] === [] ? $this->types()[$type]['body'] : null;
    }

    /** @param  list<string>  $arguments */
    private function genericBody(string $name, array $arguments): ?string
    {
        if ($name === 'Pick' && count($arguments) === 2) {
            $source = $this->objectBody($arguments[0]);
            if ($source === null) {
                return null;
            }
            preg_match_all("/'(\w+)'/", $arguments[1], $picked);
            $kept = [];
            foreach ($this->members($source) as $member => [$optional, $memberType]) {
                if (in_array($member, $picked[1], true)) {
                    $kept[] = $member.($optional ? '?' : '').': '.$memberType;
                }
            }

            return implode(';', $kept);
        }

        $type = $this->types()[$name] ?? null;
        if ($type === null || count($type['params']) !== count($arguments)) {
            return null;
        }
        $body = $type['body'];
        foreach ($type['params'] as $index => $param) {
            $body = (string) preg_replace('/\b'.preg_quote($param, '/').'\b/', '('.$arguments[$index].')', $body);
        }

        return $body;
    }

    private function withoutNull(string $type): string
    {
        $parts = array_values(array_filter($this->topLevelSplit($type, '|'), fn (string $part): bool => ! in_array($part, ['null', 'undefined', ''], true)));

        return count($parts) === 1 ? $parts[0] : implode(' | ', $parts);
    }

    /** @return list<string> the parts of $type split on $separator outside brackets, trimmed */
    private function topLevelSplit(string $type, string $separator): array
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
