<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * The admin menu tree `resources/js/kit/navigation/admin-nav.ts` read as plain data (plan-WP-09 decision 46). Moved
 * here unchanged from tests/Feature/Admin/AdminNavTest.php in step 4, so the sample data test reads the same tree to
 * prove what each sample login sees (decision 51). The rules about routes and keys stay in AdminNavRules.
 */
final class AdminNavTree
{
    public const string FILE = 'resources/js/kit/navigation/admin-nav.ts';

    /**
     * Reads a TypeScript array or object literal that is plain data: strings in single quotes, numbers, names
     * (an icon), arrays and objects with plain keys. Anything else (a call, a spread, a template string, a
     * condition) throws: the registry must stay data this test can read.
     */
    public static function parse(string $source): mixed
    {
        $at = 0;
        $length = strlen($source);
        $fail = fn (string $why): never => throw new RuntimeException("admin-nav.ts must stay plain data: {$why} at byte {$at}: ".substr($source, $at, 40));

        $skip = function () use (&$at, $source, $length, $fail): void {
            while ($at < $length) {
                if (ctype_space($source[$at])) {
                    $at++;
                } elseif (substr($source, $at, 2) === '//') {
                    $end = strpos($source, "\n", $at);
                    $at = $end === false ? $length : $end + 1;
                } elseif (substr($source, $at, 2) === '/*') {
                    $end = strpos($source, '*/', $at + 2);
                    $at = $end === false ? $fail('a comment that does not end') : $end + 2;
                } else {
                    return;
                }
            }
        };

        $value = function () use (&$value, &$at, $source, $length, $skip, $fail): mixed {
            $skip();
            if ($at >= $length) {
                $fail('the end of the file inside the tree');
            }
            $char = $source[$at];

            if ($char === "'") {
                $end = strpos($source, "'", $at + 1);
                $text = $end === false ? $fail('a string that does not end') : substr($source, $at + 1, $end - $at - 1);
                if (str_contains($text, '\\') || str_contains($text, "\n")) {
                    $fail('an escape or a line break in a string');
                }
                $at = $end + 1;

                return $text;
            }

            if ($char === '[') {
                $at++;
                $items = [];
                while (true) {
                    $skip();
                    if (($source[$at] ?? '') === ']') {
                        $at++;

                        return $items;
                    }
                    $items[] = $value();
                    $skip();
                    if (($source[$at] ?? '') === ',') {
                        $at++;
                    } elseif (($source[$at] ?? '') !== ']') {
                        $fail('something other than "," or "]" in a list');
                    }
                }
            }

            if ($char === '{') {
                $at++;
                $fields = [];
                while (true) {
                    $skip();
                    if (($source[$at] ?? '') === '}') {
                        $at++;

                        return $fields;
                    }
                    if (preg_match('/\G[A-Za-z_][A-Za-z0-9_]*/', $source, $name, 0, $at) !== 1) {
                        $fail('something other than a plain field name');
                    }
                    $at += strlen($name[0]);
                    $skip();
                    if (($source[$at] ?? '') !== ':') {
                        $fail("a field \"{$name[0]}\" with no value (shorthand is not plain data)");
                    }
                    $at++;
                    if (array_key_exists($name[0], $fields)) {
                        $fail("the field \"{$name[0]}\" twice");
                    }
                    $fields[$name[0]] = $value();
                    $skip();
                    if (($source[$at] ?? '') === ',') {
                        $at++;
                    } elseif (($source[$at] ?? '') !== '}') {
                        $fail('something other than "," or "}" in an object');
                    }
                }
            }

            if (preg_match('/\G\d+/', $source, $number, 0, $at) === 1) {
                $at += strlen($number[0]);

                return (int) $number[0];
            }

            if (preg_match('/\G[A-Za-z_][A-Za-z0-9_]*/', $source, $name, 0, $at) === 1) {
                $at += strlen($name[0]);
                $skip();
                if (in_array($source[$at] ?? '', ['(', '.', '`', '?', '['], true)) {
                    $fail("\"{$name[0]}\" is used as code, not as a name");
                }

                return ['@name' => $name[0]];
            }

            $fail('something that is not a string, a number, a name, a list or an object');
        };

        $tree = $value();
        $skip();
        if ($at !== $length) {
            $fail('more after the end of the tree');
        }

        return $tree;
    }

    /** @return list<array<string, mixed>> the tree of `export const adminNav` */
    public static function tree(): array
    {
        $source = (string) file_get_contents(base_path(self::FILE));
        if (preg_match('/^export const adminNav: NavNode\[\] = (\[.*?^\]);$/ms', $source, $match) !== 1) {
            throw new RuntimeException(self::FILE.' must hold `export const adminNav: NavNode[] = [ ... ];` with the closing `];` at the start of a line.');
        }

        return self::parse($match[1]);
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @param  list<string>  $path
     * @return list<array{node: array<string, mixed>, path: list<string>}> every node, parents before children
     */
    public static function walk(array $nodes, array $path = []): array
    {
        $all = [];
        foreach ($nodes as $node) {
            $here = [...$path, (string) ($node['key'] ?? '?')];
            $all[] = ['node' => $node, 'path' => $here];
            array_push($all, ...self::walk($node['children'] ?? [], $here));
        }

        return $all;
    }

    /**
     * The items a person with these permission keys sees, in menu order: an item shows when one of its keys is held
     * (what visibleNodes() in admin-nav.ts does; a group shows when one of its items shows).
     *
     * @param  list<string>  $permissions
     * @return list<string> the keys of the visible items
     */
    public static function visibleItems(array $permissions): array
    {
        $visible = [];
        foreach (self::walk(self::tree()) as ['node' => $node]) {
            if (! array_key_exists('children', $node) && array_intersect($node['permissions'] ?? [], $permissions) !== []) {
                $visible[] = (string) $node['key'];
            }
        }

        return $visible;
    }
}
