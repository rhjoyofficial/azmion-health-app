<?php

declare(strict_types=1);

namespace Tests\Architecture\Support;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Reads our PHP source with PHP's own tokenizer, so comments, method names ($x->date()) and
 * declarations (function date()) are never mistaken for calls. Pest arch rules see only class
 * dependencies; these checks cover what they cannot: global function calls, static calls, casts, SQL text.
 */
final class SourceScan
{
    /**
     * @param  list<string>  $skipDirs  paths relative to app/, e.g. 'Core/Time'
     * @return list<string> absolute paths of every PHP file under app/
     */
    public static function appFiles(array $skipDirs = []): array
    {
        $root = self::serverRoot().'/app';
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            foreach ($skipDirs as $skip) {
                if (str_starts_with($relative, rtrim($skip, '/').'/')) {
                    continue 2;
                }
            }
            $files[] = $file->getPathname();
        }
        sort($files);

        return $files;
    }

    /**
     * Calls to the named global functions, e.g. now(), round(). Method calls, static calls,
     * declarations and namespaced names of the same spelling are not counted.
     *
     * @param  list<string>  $files
     * @param  list<string>  $functions  lower case
     * @return list<string> "path:line name()" for each call found
     */
    public static function globalCalls(array $files, array $functions): array
    {
        $found = [];
        foreach ($files as $path) {
            $tokens = self::tokens($path);
            foreach ($tokens as $i => $token) {
                if (! is_array($token) || ! in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)) {
                    continue;
                }
                $name = strtolower(ltrim($token[1], '\\'));
                if (! in_array($name, $functions, true) || self::next($tokens, $i) !== '(') {
                    continue;
                }
                $before = self::previous($tokens, $i);
                if (in_array($before, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST], true)) {
                    continue;
                }
                $found[] = self::where($path, $token[2])." {$name}()";
            }
        }

        return $found;
    }

    /**
     * Static calls like Carbon::now() on the named classes (short or fully qualified names).
     *
     * @param  list<string>  $files
     * @param  list<string>  $classes  short names, e.g. 'Carbon'
     * @param  list<string>  $methods  lower case
     * @return list<string>
     */
    public static function staticCalls(array $files, array $classes, array $methods): array
    {
        $found = [];
        foreach ($files as $path) {
            $tokens = self::tokens($path);
            foreach ($tokens as $i => $token) {
                if (! is_array($token) || $token[0] !== T_DOUBLE_COLON) {
                    continue;
                }
                $class = self::previousToken($tokens, $i);
                $method = self::nextToken($tokens, $i);
                if ($class === null || $method === null) {
                    continue;
                }
                $short = substr((string) strrchr('\\'.$class[1], '\\'), 1);
                if (in_array($short, $classes, true) && in_array(strtolower($method[1]), $methods, true)) {
                    $found[] = self::where($path, $method[2])." {$short}::{$method[1]}()";
                }
            }
        }

        return $found;
    }

    /**
     * Constructions that read the current time: `new DateTime()`, `new DateTime`, `new Carbon('now')`,
     * `new CarbonImmutable('+1 day')`, `new DateTimeImmutable(null)`. An argument that is a variable or any other
     * expression is not judged (that parses a time the code was given).
     *
     * @param  list<string>  $files
     * @param  list<string>  $classes  short names, e.g. 'DateTime'
     * @return list<string>
     */
    public static function nowConstructions(array $files, array $classes): array
    {
        $found = [];
        foreach ($files as $path) {
            $tokens = self::tokens($path);
            foreach ($tokens as $i => $token) {
                if (! is_array($token) || $token[0] !== T_NEW) {
                    continue;
                }
                $at = self::nextIndex($tokens, $i);
                $class = $at === null ? null : $tokens[$at];
                if (! is_array($class) || ! in_array($class[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                    continue;
                }
                $short = substr((string) strrchr('\\'.$class[1], '\\'), 1);
                if (in_array($short, $classes, true) && self::readsNow($tokens, $at)) {
                    $found[] = self::where($path, $class[2])." new {$short}()";
                }
            }
        }

        return $found;
    }

    /**
     * Static calls that read the current time through a parser: `Carbon::parse()`, `Carbon::parse('now')`,
     * `CarbonImmutable::make('tomorrow')`. A variable or other expression as the argument is not judged.
     *
     * @param  list<string>  $files
     * @param  list<string>  $classes  short names
     * @param  list<string>  $methods  lower case
     * @return list<string>
     */
    public static function nowParses(array $files, array $classes, array $methods): array
    {
        $found = [];
        foreach ($files as $path) {
            $tokens = self::tokens($path);
            foreach ($tokens as $i => $token) {
                if (! is_array($token) || $token[0] !== T_DOUBLE_COLON) {
                    continue;
                }
                $class = self::previousToken($tokens, $i);
                $at = self::nextIndex($tokens, $i);
                $method = $at === null ? null : $tokens[$at];
                if ($class === null || ! is_array($method)) {
                    continue;
                }
                $short = substr((string) strrchr('\\'.$class[1], '\\'), 1);
                if (in_array($short, $classes, true) && in_array(strtolower($method[1]), $methods, true)
                    && self::readsNow($tokens, $at)) {
                    $found[] = self::where($path, $method[2])." {$short}::{$method[1]}()";
                }
            }
        }

        return $found;
    }

    /**
     * Division and power operators (`/`, `/=`, `**`, `**=`): in money code they give a float. Use intdiv().
     *
     * @param  list<string>  $files
     * @return list<string>
     */
    public static function divisionUse(array $files): array
    {
        $found = [];
        foreach ($files as $path) {
            $line = 1;
            foreach (self::tokens($path) as $token) {
                if (is_array($token)) {
                    $line = $token[2];
                    if (in_array($token[0], [T_DIV_EQUAL, T_POW, T_POW_EQUAL], true)) {
                        $found[] = self::where($path, $line)." {$token[1]}";
                    }
                    $line += substr_count($token[1], "\n");

                    continue;
                }
                if ($token === '/') {
                    $found[] = self::where($path, $line).' /';
                }
            }
        }

        return $found;
    }

    /**
     * Floating point in any form: the float type, (float) casts, float literals.
     *
     * @param  list<string>  $files
     * @return list<string>
     */
    public static function floatUse(array $files): array
    {
        $found = [];
        foreach ($files as $path) {
            foreach (self::tokens($path) as $token) {
                if (! is_array($token)) {
                    continue;
                }
                $isFloatType = $token[0] === T_STRING && strtolower($token[1]) === 'float';
                if ($isFloatType || $token[0] === T_DOUBLE_CAST || $token[0] === T_DNUMBER) {
                    $found[] = self::where($path, $token[2])." {$token[1]}";
                }
            }
        }

        return $found;
    }

    /**
     * String literals (quoted or heredoc) that name one of the tables, i.e. raw SQL or query builder access.
     *
     * @param  list<string>  $files
     * @param  list<string>  $tables
     * @return list<string>
     */
    public static function tableMentions(array $files, array $tables): array
    {
        $pattern = '/\b('.implode('|', array_map('preg_quote', $tables)).')\b/';
        $found = [];
        foreach ($files as $path) {
            foreach (self::tokens($path) as $token) {
                if (is_array($token)
                    && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)
                    && preg_match($pattern, $token[1], $match) === 1) {
                    $found[] = self::where($path, $token[2])." '{$match[1]}'";
                }
            }
        }

        return $found;
    }

    /** apps/server, found from this file so the scan needs no booted app. */
    private static function serverRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return list<array{0:int,1:string,2:int}|string> */
    private static function tokens(string $path): array
    {
        /** @var list<array{0:int,1:string,2:int}|string> */
        return token_get_all((string) file_get_contents($path));
    }

    /** @param list<array{0:int,1:string,2:int}|string> $tokens */
    private static function next(array $tokens, int $i): ?string
    {
        $token = self::nextToken($tokens, $i);

        return $token === null ? null : $token[1];
    }

    /** @param list<array{0:int,1:string,2:int}|string> $tokens */
    private static function previous(array $tokens, int $i): ?int
    {
        $token = self::previousToken($tokens, $i);

        return $token === null ? null : $token[0];
    }

    /**
     * True when the call or construction whose name is at $nameIndex reads the current time: no parentheses,
     * no argument, null, or a first argument that is a literal string PHP reads relative to now.
     *
     * @param  list<array{0:int,1:string,2:int}|string>  $tokens
     */
    private static function readsNow(array $tokens, int $nameIndex): bool
    {
        $open = self::nextIndex($tokens, $nameIndex);
        if ($open === null || $tokens[$open] !== '(') {
            return true;
        }
        $first = self::nextIndex($tokens, $open);
        if ($first === null) {
            return false;
        }
        $argument = $tokens[$first];
        if ($argument === ')') {
            return true;
        }
        $after = self::nextIndex($tokens, $first);
        if ($after === null || ! in_array($tokens[$after], [',', ')'], true) || ! is_array($argument)) {
            return false;
        }
        if ($argument[0] === T_STRING && strtolower($argument[1]) === 'null') {
            return true;
        }

        return $argument[0] === T_CONSTANT_ENCAPSED_STRING && self::isRelativeTime(substr($argument[1], 1, -1));
    }

    /** '', 'now', 'today', '+1 day', 'next monday', '3 days ago', 'first day of next month' and the like. */
    private static function isRelativeTime(string $text): bool
    {
        $text = strtolower(trim($text));

        return $text === '' || preg_match(
            '/^(now|today|tomorrow|yesterday|midnight|noon|next\b|last\b|this\b|first day of|[+-]\s*\d|\d+\s*[a-z]+\s+ago\b)/',
            $text,
        ) === 1;
    }

    /** @param list<array{0:int,1:string,2:int}|string> $tokens */
    private static function nextIndex(array $tokens, int $i): ?int
    {
        for ($j = $i + 1, $n = count($tokens); $j < $n; $j++) {
            $token = $tokens[$j];
            if (is_string($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                return $j;
            }
        }

        return null;
    }

    /**
     * @param  list<array{0:int,1:string,2:int}|string>  $tokens
     * @return array{0:int,1:string,2:int}|null
     */
    private static function nextToken(array $tokens, int $i): ?array
    {
        for ($j = $i + 1, $n = count($tokens); $j < $n; $j++) {
            $token = $tokens[$j];
            if (is_string($token)) {
                return [0, $token, 0];
            }
            if (! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                return $token;
            }
        }

        return null;
    }

    /**
     * @param  list<array{0:int,1:string,2:int}|string>  $tokens
     * @return array{0:int,1:string,2:int}|null
     */
    private static function previousToken(array $tokens, int $i): ?array
    {
        for ($j = $i - 1; $j >= 0; $j--) {
            $token = $tokens[$j];
            if (is_string($token)) {
                return [0, $token, 0];
            }
            if (! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                return $token;
            }
        }

        return null;
    }

    private static function where(string $path, int $line): string
    {
        return str_replace('\\', '/', substr($path, strlen(self::serverRoot()) + 1)).":{$line}";
    }
}
