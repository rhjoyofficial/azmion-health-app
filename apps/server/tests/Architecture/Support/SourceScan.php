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
     * Calls to the named functions, e.g. now(), round(), however they are written: `now()`, `\now()`,
     * `\Illuminate\Support\now()`, or an alias from `use function Illuminate\Support\now as clk;`.
     * The function's own name (last part) is what counts. Method calls, static calls and declarations are not counted.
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
            $imported = self::imports($tokens)['function'];
            foreach ($tokens as $i => $token) {
                if (is_array($token) && self::isFunctionCall($tokens, $i, $imported, $functions)) {
                    $found[] = self::where($path, $token[2])." {$token[1]}()";
                }
            }
        }

        return $found;
    }

    /**
     * Static calls like Carbon::now() on the named classes. The class is matched after the file's `use` imports
     * are applied, so `use Carbon\CarbonImmutable as Clk; Clk::now()` counts and an unrelated class imported
     * under a time class's name does not.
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
            $imported = self::imports($tokens)['class'];
            foreach ($tokens as $i => $token) {
                if (! is_array($token) || $token[0] !== T_DOUBLE_COLON) {
                    continue;
                }
                $class = self::previousToken($tokens, $i);
                $method = self::nextToken($tokens, $i);
                if ($class === null || $method === null) {
                    continue;
                }
                $short = self::shortName(self::resolveClass($class[1], $imported));
                if (in_array($short, $classes, true) && in_array(strtolower($method[1]), $methods, true)) {
                    $found[] = self::where($path, $method[2])." {$class[1]}::{$method[1]}()";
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
            $imported = self::imports($tokens)['class'];
            foreach ($tokens as $i => $token) {
                if (! is_array($token) || $token[0] !== T_NEW) {
                    continue;
                }
                $at = self::nextIndex($tokens, $i);
                $class = $at === null ? null : $tokens[$at];
                if (! is_array($class) || ! in_array($class[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                    continue;
                }
                $short = self::shortName(self::resolveClass($class[1], $imported));
                if (in_array($short, $classes, true) && self::readsNow($tokens, $at)) {
                    $found[] = self::where($path, $class[2])." new {$class[1]}()";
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
            $imported = self::imports($tokens)['class'];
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
                $short = self::shortName(self::resolveClass($class[1], $imported));
                if (in_array($short, $classes, true) && in_array(strtolower($method[1]), $methods, true)
                    && self::readsNow($tokens, $at)) {
                    $found[] = self::where($path, $method[2])." {$class[1]}::{$method[1]}()";
                }
            }
        }

        return $found;
    }

    /**
     * String literals that are exactly one of the values, e.g. 'REQUEST_TIME' in `$_SERVER['REQUEST_TIME']`
     * or `request()->server('REQUEST_TIME')`.
     *
     * @param  list<string>  $files
     * @param  list<string>  $values
     * @return list<string>
     */
    public static function literals(array $files, array $values): array
    {
        $found = [];
        foreach ($files as $path) {
            foreach (self::tokens($path) as $token) {
                if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING
                    && in_array(substr($token[1], 1, -1), $values, true)) {
                    $found[] = self::where($path, $token[2])." {$token[1]}";
                }
            }
        }

        return $found;
    }

    /**
     * Fractional numeric strings next to an arithmetic operator: `$taka * '0.5'`, `'1e3' + $x`, `$x *= '2.50'`.
     * PHP turns them into floats. An integer string ('2') or a string used any other way is not counted.
     *
     * @param  list<string>  $files
     * @return list<string>
     */
    public static function fractionalStringMath(array $files): array
    {
        $operators = ['*', '+', '-', '%', '/', T_MUL_EQUAL, T_PLUS_EQUAL, T_MINUS_EQUAL, T_MOD_EQUAL, T_DIV_EQUAL, T_POW, T_POW_EQUAL];
        $found = [];
        foreach ($files as $path) {
            $tokens = self::tokens($path);
            foreach ($tokens as $i => $token) {
                if (! is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
                    continue;
                }
                $text = substr($token[1], 1, -1);
                if (! is_numeric($text) || strpbrk($text, '.eE') === false) {
                    continue;
                }
                // A one-character token comes back as [0, '*', 0]; any other as [T_MUL_EQUAL, '*=', line].
                $kind = fn (?array $side): int|string|null => $side === null ? null : ($side[0] === 0 ? $side[1] : $side[0]);
                if (in_array($kind(self::previousToken($tokens, $i)), $operators, true)
                    || in_array($kind(self::nextToken($tokens, $i)), $operators, true)) {
                    $found[] = self::where($path, $token[2])." {$token[1]}";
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

    /**
     * Reads of one table in string literals, stricter than tableMentions (a permission key such as
     * `admin.areas.manage` is no read): the bare name (`DB::table('areas')`, `Rule::exists('areas', ...)`), a column
     * of it (`'areas.id'`), or SQL that names it after FROM, JOIN, INTO or UPDATE.
     *
     * @param  list<string>  $files
     * @return list<string> "path:line 'literal'" for each read found
     */
    public static function tableReads(array $files, string $table): array
    {
        $name = preg_quote($table, '/');
        $found = [];
        foreach ($files as $path) {
            foreach (self::tokens($path) as $token) {
                if (! is_array($token) || ! in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                    continue;
                }
                $text = $token[0] === T_CONSTANT_ENCAPSED_STRING ? substr($token[1], 1, -1) : $token[1];
                if ($text === $table || preg_match("/^{$name}\\.\\w+$/", $text) === 1
                    || preg_match("/\\b(from|join|into|update)\\s+\"?{$name}\\b/i", $text) === 1) {
                    $found[] = self::where($path, $token[2])." '{$text}'";
                }
            }
        }

        return $found;
    }

    /**
     * Parsing by format where PHP fills every field the format leaves out from the current time:
     * `Carbon::createFromFormat('Y-m-d', $s)`, `date_create_from_format($format, $s)`. Allowed only when the
     * format is a literal holding `!` or `|` (which reset the missing fields to zero instead).
     *
     * @param  list<string>  $files
     * @param  list<string>  $classes  short names
     * @param  list<string>  $methods  lower case
     * @param  list<string>  $functions  lower case
     * @return list<string>
     */
    public static function nowFormats(array $files, array $classes, array $methods, array $functions): array
    {
        $found = [];
        foreach ($files as $path) {
            $tokens = self::tokens($path);
            $imports = self::imports($tokens);
            foreach ($tokens as $i => $token) {
                if (! is_array($token)) {
                    continue;
                }
                // $call = [index of the called name, label, line] when this token starts a parse by format.
                $call = null;
                if ($token[0] === T_DOUBLE_COLON) {
                    $class = self::previousToken($tokens, $i);
                    $at = self::nextIndex($tokens, $i);
                    $method = $at === null ? null : $tokens[$at];
                    if ($at !== null && $class !== null && is_array($method) && in_array(strtolower($method[1]), $methods, true)
                        && in_array(self::shortName(self::resolveClass($class[1], $imports['class'])), $classes, true)) {
                        $call = [$at, "{$class[1]}::{$method[1]}()", $method[2]];
                    }
                } elseif (self::isFunctionCall($tokens, $i, $imports['function'], $functions)) {
                    $call = [$i, "{$token[1]}()", $token[2]];
                }
                if ($call === null) {
                    continue;
                }
                $format = self::firstLiteral($tokens, $call[0]);
                if (! is_string($format) || ! self::resetsMissingFields($format)) {
                    $found[] = self::where($path, $call[2])." {$call[1]}";
                }
            }
        }

        return $found;
    }

    /**
     * `call_user_func('now')`, `call_user_func_array('time', [])`: a refused function handed over by its name.
     *
     * @param  list<string>  $files
     * @param  list<string>  $functions  lower case, the refused ones
     * @return list<string>
     */
    public static function callbackCalls(array $files, array $functions): array
    {
        $found = [];
        foreach ($files as $path) {
            $tokens = self::tokens($path);
            $imported = self::imports($tokens)['function'];
            foreach ($tokens as $i => $token) {
                if (! is_array($token) || ! self::isFunctionCall($tokens, $i, $imported, ['call_user_func', 'call_user_func_array'])) {
                    continue;
                }
                $callback = self::firstLiteral($tokens, $i);
                if (is_string($callback) && in_array(strtolower(self::shortName(ltrim($callback, '\\'))), $functions, true)) {
                    $found[] = self::where($path, $token[2])." {$token[1]}('{$callback}')";
                }
            }
        }

        return $found;
    }

    /**
     * Every PHP file under the given folders of apps/server (e.g. 'app', 'database'), minus the skipped sub-folders.
     *
     * @param  list<string>  $dirs  relative to apps/server
     * @param  list<string>  $skipDirs  relative to apps/server, e.g. 'database/sample'
     * @return list<string>
     */
    public static function serverFiles(array $dirs, array $skipDirs = []): array
    {
        $root = self::serverRoot();
        $files = [];
        foreach ($dirs as $dir) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$dir}", RecursiveDirectoryIterator::SKIP_DOTS));

            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                foreach ($skipDirs as $skip) {
                    if (str_starts_with($relative, rtrim($skip, '/').'/')) {
                        continue 2;
                    }
                }
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /**
     * Method calls by name on any object: `$x->login(`, `$x?->login(`, `auth()->login(`, `Auth::guard()->login(`.
     * Declarations (`function login(`) and static calls are not counted (use staticCalls for those).
     *
     * @param  list<string>  $files
     * @param  list<string>  $methods  lower case
     * @return list<string> "path:line ->name()" for each call found
     */
    public static function methodCalls(array $files, array $methods): array
    {
        $found = [];
        foreach ($files as $path) {
            $tokens = self::tokens($path);
            foreach ($tokens as $i => $token) {
                if (! is_array($token) || ! in_array($token[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)) {
                    continue;
                }
                $nameIndex = self::nextIndex($tokens, $i);
                $name = $nameIndex === null ? null : $tokens[$nameIndex];
                if (! is_array($name) || $name[0] !== T_STRING || ! in_array(strtolower($name[1]), $methods, true)
                    || self::next($tokens, $nameIndex) !== '(') {
                    continue;
                }
                $found[] = self::where($path, $name[2])." ->{$name[1]}()";
            }
        }

        return $found;
    }

    /**
     * Calls of the "acting for" question that do not say for what (shared base of WP-08 and WP-09, review R2):
     * `->actingFor($user, $person)` or `->actsFor($user, $person)` with no third argument; a scope written as a
     * literal that is empty, a wildcard or anything but a plain lower-case word (`''`, `'*'`, `'vault_*'`, null);
     * a call that spreads its arguments or is taken as a callable (`->actingFor(...)`), because then the scope is
     * not in the source. A scope given as a variable, a constant or an enum value is accepted here: BasePolicy
     * refuses a bad one when it runs. Declarations (`function actsFor(`) are not calls.
     *
     * @param  list<string>  $files
     * @return list<string> "path:line ->name() why" for each call found
     */
    public static function actingForWithoutScope(array $files): array
    {
        $found = [];
        foreach ($files as $path) {
            $tokens = self::tokens($path);
            foreach ($tokens as $i => $token) {
                if (! is_array($token) || $token[0] !== T_STRING || ! in_array(strtolower($token[1]), ['actingfor', 'actsfor'], true)
                    || ! in_array(self::previous($tokens, $i), [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
                    continue;
                }
                $open = self::nextIndex($tokens, $i);
                if ($open === null || $tokens[$open] !== '(') {
                    continue;
                }
                $why = self::scopeProblem(self::callArguments($tokens, $open));
                if ($why !== null) {
                    $found[] = self::where($path, $token[2])." ->{$token[1]}() {$why}";
                }
            }
        }

        return $found;
    }

    /**
     * Every place that MAKES a cookie of one of the given names: `cookie('x', ...)`, `Cookie::make('x', ...)` (also create,
     * forever, queue and expire, on the facade and on Symfony's class), `new Cookie('x', ...)`, `cookie()->make('x', ...)`
     * and `$response->cookie('x', $value)`. A name counts when the first argument (or `name:`) holds it as a string or as
     * a constant of that name (`UiPreferences::LOCALE_COOKIE`). Reading is no hit: `$request->cookie('x')`.
     *
     * @param  list<string>  $files
     * @param  list<string>  $names  the cookie names
     * @param  list<string>  $constants  the constants that hold them, without their class
     * @return list<string> "path:line makes a cookie with cookie" for each one found
     */
    public static function cookiesMade(array $files, array $names, array $constants): array
    {
        $makers = ['make', 'create', 'forever', 'queue', 'expire'];
        $found = [];
        foreach ($files as $path) {
            $tokens = self::tokens($path);
            $imports = self::imports($tokens);
            foreach ($tokens as $i => $token) {
                if (! is_array($token) || ! in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                    continue;
                }
                $open = self::nextIndex($tokens, $i);
                if ($open === null || $tokens[$open] !== '(') {
                    continue;
                }
                $name = strtolower($token[1]);
                $before = self::previous($tokens, $i);
                $onObject = in_array($before, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true);
                $class = strtolower(self::shortName(self::resolveClass($token[1], $imports['class'])));
                $arguments = self::callArguments($tokens, $open);
                $makes = self::isFunctionCall($tokens, $i, $imports['function'], ['cookie'])
                    || ($before === T_NEW && $class === 'cookie')
                    || (in_array($name, $makers, true) && ($onObject || $before === T_DOUBLE_COLON))
                    || ($name === 'cookie' && $onObject && count($arguments) > 1);
                if ($makes && self::firstArgumentNames($arguments, $names, $constants)) {
                    $found[] = self::where($path, $token[2])." makes a cookie with {$token[1]}";
                }
            }
        }

        return $found;
    }

    /**
     * @param  list<list<array{0:int,1:string,2:int}|string>>  $arguments
     * @param  list<string>  $names
     * @param  list<string>  $constants
     */
    private static function firstArgumentNames(array $arguments, array $names, array $constants): bool
    {
        $candidates = [];
        foreach ($arguments as $position => $argument) {
            $named = is_array($argument[0]) && $argument[0][0] === T_STRING && ($argument[1] ?? null) === ':';
            // A list as first argument is a row, not a name: `->create(['locale' => 'bn'])` makes a model.
            if ($argument[0] === '[') {
                continue;
            }
            if ($named ? strtolower($argument[0][1]) === 'name' : $position === 0) {
                $candidates = [...$candidates, ...$argument];
            }
        }
        foreach ($candidates as $token) {
            if (is_array($token) && ($token[0] === T_CONSTANT_ENCAPSED_STRING
                ? in_array(substr($token[1], 1, -1), $names, true)
                : $token[0] === T_STRING && in_array($token[1], $constants, true))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The arguments of the call whose `(` is at $open, split at the top-level commas; whitespace and comments left out.
     *
     * @param  list<array{0:int,1:string,2:int}|string>  $tokens
     * @return list<list<array{0:int,1:string,2:int}|string>>
     */
    private static function callArguments(array $tokens, int $open): array
    {
        $arguments = [];
        $current = [];
        $depth = 0;
        for ($j = $open + 1, $n = count($tokens); $j < $n; $j++) {
            $token = $tokens[$j];
            if (is_array($token)) {
                if (in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                if (in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                    $depth++;
                }
            } elseif (in_array($token, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($token, [')', ']', '}'], true)) {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($token === ',' && $depth === 0) {
                $arguments[] = $current;
                $current = [];

                continue;
            }
            $current[] = $token;
        }
        if ($current !== []) {
            $arguments[] = $current;
        }

        return $arguments;
    }

    /**
     * Why the scope of an "acting for" call is not usable, or null when it is (see actingForWithoutScope()).
     *
     * @param  list<list<array{0:int,1:string,2:int}|string>>  $arguments
     */
    private static function scopeProblem(array $arguments): ?string
    {
        $positional = [];
        $named = [];
        foreach ($arguments as $argument) {
            $first = $argument[0];
            if (is_array($first) && $first[0] === T_ELLIPSIS) {
                return count($argument) === 1 ? 'is taken as a callable, so its scope is not in the source' : 'spreads its arguments, so its scope is not in the source';
            }
            if (is_array($first) && $first[0] === T_STRING && ($argument[1] ?? null) === ':') {
                $named[strtolower($first[1])] = array_slice($argument, 2);

                continue;
            }
            $positional[] = $argument;
        }

        $scope = $named['scope'] ?? $positional[2] ?? null;
        if ($scope === null || $scope === []) {
            return 'has no scope argument';
        }
        $only = count($scope) === 1 ? $scope[0] : null;
        if (is_array($only) && $only[0] === T_STRING && in_array(strtolower($only[1]), ['null', 'true', 'false'], true)) {
            return "has no scope ({$only[1]})";
        }
        if (is_array($only) && $only[0] === T_CONSTANT_ENCAPSED_STRING && preg_match('/^[a-z][a-z0-9_]*$/', substr($only[1], 1, -1)) !== 1) {
            return "has an empty or wildcard scope ({$only[1]})";
        }

        return null;
    }

    /**
     * Every use of a row's version (shared base, independent verification finding C-1): `ETag::check(`,
     * `ETag::touch(` and `ETag::of(`, each with the table it names. The table must stand in the source as a plain
     * string literal (first, or as `table:`). Anything else comes back with a null table: a variable, a constant,
     * an expression, spread arguments, the method taken as a callable. Then no test can say which table it is.
     * `self::of()` inside ETag itself is not a use (it passes on the table it was given).
     *
     * @param  list<string>  $files
     * @return list<array{call: string, table: string|null}> "path:line ETag::check()" and the table
     */
    public static function rowVersionCalls(array $files): array
    {
        $found = [];
        foreach ($files as $path) {
            $tokens = self::tokens($path);
            $imported = self::imports($tokens)['class'];
            foreach ($tokens as $i => $token) {
                if (! is_array($token) || $token[0] !== T_DOUBLE_COLON) {
                    continue;
                }
                $class = self::previousToken($tokens, $i);
                $at = self::nextIndex($tokens, $i);
                $method = $at === null ? null : $tokens[$at];
                if ($at === null || $class === null || ! is_array($method) || ! in_array(strtolower($method[1]), ['check', 'touch', 'of'], true)
                    || self::shortName(self::resolveClass($class[1], $imported)) !== 'ETag') {
                    continue;
                }
                $open = self::nextIndex($tokens, $at);
                if ($open === null || $tokens[$open] !== '(') {
                    continue;
                }
                $found[] = [
                    'call' => self::where($path, $method[2])." {$class[1]}::{$method[1]}()",
                    'table' => self::tableArgument(self::callArguments($tokens, $open)),
                ];
            }
        }

        return $found;
    }

    /**
     * The table a row version call names, when it is a plain string literal: the first argument, or `table:`.
     *
     * @param  list<list<array{0:int,1:string,2:int}|string>>  $arguments
     */
    private static function tableArgument(array $arguments): ?string
    {
        foreach ($arguments as $index => $argument) {
            $first = $argument[0];
            $named = is_array($first) && $first[0] === T_STRING && ($argument[1] ?? null) === ':';
            if ($named ? strtolower($first[1]) !== 'table' : $index !== 0) {
                continue;
            }
            $value = $named ? array_slice($argument, 2) : $argument;
            $only = count($value) === 1 ? $value[0] : null;

            return is_array($only) && $only[0] === T_CONSTANT_ENCAPSED_STRING ? substr($only[1], 1, -1) : null;
        }

        return null;
    }

    /**
     * Float constants: M_PI, M_E and every other M_*, INF, NAN, PHP_FLOAT_*. Class constants (`self::INF`)
     * and declarations are not counted.
     *
     * @param  list<string>  $files
     * @return list<string>
     */
    public static function floatConstants(array $files): array
    {
        $found = [];
        foreach ($files as $path) {
            $tokens = self::tokens($path);
            foreach ($tokens as $i => $token) {
                if (! is_array($token) || ! in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)
                    || preg_match('/^(M_[A-Z0-9_]+|INF|NAN|PHP_FLOAT_[A-Z_]+)$/', ltrim($token[1], '\\')) !== 1
                    || self::next($tokens, $i) === '('
                    || in_array(self::previous($tokens, $i), [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_CONST, T_FUNCTION], true)) {
                    continue;
                }
                $found[] = self::where($path, $token[2])." {$token[1]}";
            }
        }

        return $found;
    }

    /**
     * True when the name at $i calls one of the functions (after `use function` aliases; last part of the name),
     * not a method, static call, declaration or construction.
     *
     * @param  list<array{0:int,1:string,2:int}|string>  $tokens
     * @param  array<string, string>  $imported
     * @param  list<string>  $functions  lower case
     */
    private static function isFunctionCall(array $tokens, int $i, array $imported, array $functions): bool
    {
        $token = $tokens[$i];
        if (! is_array($token) || ! in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            return false;
        }
        $written = ltrim($token[1], '\\');
        $name = strtolower(self::shortName($imported[strtolower($written)] ?? $written));

        return in_array($name, $functions, true) && self::next($tokens, $i) === '('
            && ! in_array(self::previous($tokens, $i), [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST], true);
    }

    /**
     * The first argument of the call whose name is at $nameIndex, when it is a plain string literal (without its
     * quotes); false for any other argument; null for no parentheses or no argument.
     *
     * @param  list<array{0:int,1:string,2:int}|string>  $tokens
     */
    private static function firstLiteral(array $tokens, int $nameIndex): string|false|null
    {
        $open = self::nextIndex($tokens, $nameIndex);
        if ($open === null || $tokens[$open] !== '(') {
            return null;
        }
        $first = self::nextIndex($tokens, $open);
        if ($first === null || $tokens[$first] === ')') {
            return null;
        }
        $argument = $tokens[$first];
        $after = self::nextIndex($tokens, $first);
        if (! is_array($argument) || $argument[0] !== T_CONSTANT_ENCAPSED_STRING || $after === null || ! in_array($tokens[$after], [',', ')'], true)) {
            return false;
        }

        // The string's value, not its source text: '\\' is one backslash, "\\!" is a backslash and a `!`.
        $inner = substr($argument[1], 1, -1);

        return $argument[1][0] === "'" ? strtr($inner, ['\\\\' => '\\', "\\'" => "'"]) : stripcslashes($inner);
    }

    /**
     * True when a date format holds an unescaped `!` or `|`, which set the fields the format leaves out to zero
     * instead of now. A backslash makes the next character literal: `\!` is text, `\\!` is a backslash and a real `!`.
     */
    private static function resetsMissingFields(string $format): bool
    {
        for ($i = 0, $n = strlen($format); $i < $n; $i++) {
            if ($format[$i] === '\\') {
                $i++;
            } elseif ($format[$i] === '!' || $format[$i] === '|') {
                return true;
            }
        }

        return false;
    }

    /** apps/server, found from this file so the scan needs no booted app. */
    private static function serverRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * The file's top-level `use` imports, alias (lower case) => full name, for classes and for functions.
     * Handles `use A\B;`, `use A\B as C;`, `use A\{B, C as D};`, `use A, B;` and `use function A\b as c;`.
     * Trait `use` inside a class and closure `use (...)` are not imports and are skipped.
     *
     * @param  list<array{0:int,1:string,2:int}|string>  $tokens
     * @return array{class: array<string, string>, function: array<string, string>}
     */
    private static function imports(array $tokens): array
    {
        $imports = ['class' => [], 'function' => [], 'const' => []];
        $depth = 0;
        for ($i = 0, $n = count($tokens); $i < $n; $i++) {
            $token = $tokens[$i];
            if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;

                continue;
            }
            if ($token === '}') {
                $depth--;

                continue;
            }
            if ($depth > 0 || ! is_array($token) || $token[0] !== T_USE || (self::previousToken($tokens, $i)[1] ?? null) === ')') {
                continue;
            }

            $statementKind = $kind = 'class';
            $prefix = $name = '';
            $alias = null;
            $inGroup = $readingAlias = false;
            for ($i++; $i < $n && $tokens[$i] !== ';'; $i++) {
                $part = $tokens[$i];
                if (is_string($part)) {
                    if ($part === '{') {
                        $inGroup = true;
                        $prefix = $name;
                        $name = '';
                    } elseif ($part === ',' || $part === '}') {
                        self::addImport($imports, $kind, $prefix, $name, $alias);
                        $kind = $statementKind;
                        $name = '';
                        $alias = null;
                        $readingAlias = false;
                    }

                    continue;
                }
                if ($part[0] === T_FUNCTION || $part[0] === T_CONST) {
                    $kind = $part[0] === T_FUNCTION ? 'function' : 'const';
                    if (! $inGroup) {
                        $statementKind = $kind;
                    }
                } elseif ($part[0] === T_AS) {
                    $readingAlias = true;
                } elseif ($part[0] === T_NS_SEPARATOR) {
                    $name .= '\\';
                } elseif (in_array($part[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                    if ($readingAlias) {
                        $alias = $part[1];
                    } else {
                        $name .= ltrim($part[1], '\\');
                    }
                }
            }
            self::addImport($imports, $kind, $prefix, $name, $alias);
        }

        return ['class' => $imports['class'], 'function' => $imports['function']];
    }

    /**
     * Adds one finished import clause (prefix + name, optional alias) to the list of its kind.
     *
     * @param  array<string, array<string, string>>  $imports
     */
    private static function addImport(array &$imports, string $kind, string $prefix, string $name, ?string $alias): void
    {
        if ($name !== '') {
            $full = $prefix.$name;
            $imports[$kind][strtolower($alias ?? self::shortName($full))] = $full;
        }
    }

    /**
     * The full class name a written name stands for after the file's imports: `Clk` with
     * `use Carbon\CarbonImmutable as Clk;` is Carbon\CarbonImmutable. A name with no import stays as written.
     *
     * @param  array<string, string>  $imported
     */
    private static function resolveClass(string $written, array $imported): string
    {
        if (str_starts_with($written, '\\')) {
            return ltrim($written, '\\');
        }
        $parts = explode('\\', $written, 2);
        $base = $imported[strtolower($parts[0])] ?? $parts[0];

        return isset($parts[1]) ? $base.'\\'.$parts[1] : $base;
    }

    /** The last part of a name: Carbon\CarbonImmutable gives CarbonImmutable. */
    private static function shortName(string $name): string
    {
        return substr((string) strrchr('\\'.$name, '\\'), 1);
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
