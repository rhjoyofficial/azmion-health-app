<?php

declare(strict_types=1);

namespace App\Core\Logging;

use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

/**
 * The one way an exception is written down (plan-WP-12, T11): in the log (AllowlistProcessor), in the table `failed_jobs` and in
 * what Horizon keeps for its page. PHP's own text of an exception holds the arguments of every call (a PIN, a phone number) and,
 * after a write that failed, its values twice: Laravel writes them into the statement, and PostgreSQL adds the whole row
 * ("DETAIL: Failing row contains ..."). What is kept is what a repair needs: the class, the code and the rule that was broken, the
 * statement with its question marks, the file, the line and the calls.
 */
final class ErrorText
{
    private const int MAX_FRAMES = 30;

    /** How many causes behind the exception are written down. */
    private const int MAX_CAUSES = 3;

    /** The message of this exception without the values of the database, phone numbers and tokens masked. */
    public static function message(Throwable $thrown): string
    {
        return AllowlistProcessor::mask(self::readable(self::withoutValues($thrown)));
    }

    /** A text that was built from the message of this exception, as the framework does for the line of the log. */
    public static function within(string $text, Throwable $thrown): string
    {
        return self::replaceIn($text, $thrown);
    }

    /** @return array{class: string, message: string, code: int, file: string, trace: list<string>, previous: array<string, mixed>|null} */
    public static function toArray(Throwable $thrown, int $depth = 0): array
    {
        $frames = [];
        foreach (array_slice($thrown->getTrace(), 0, self::MAX_FRAMES) as $frame) {
            $where = isset($frame['file']) ? $frame['file'].':'.($frame['line'] ?? 0) : '[internal]';
            $call = ($frame['class'] ?? '').($frame['type'] ?? '').$frame['function'].'()';
            $frames[] = self::readable("{$where} {$call}");
        }
        $previous = $thrown->getPrevious();

        return [
            'class' => self::readable($thrown::class),
            'message' => self::message($thrown),
            'code' => is_int($thrown->getCode()) ? $thrown->getCode() : 0,
            'file' => $thrown->getFile().':'.$thrown->getLine(),
            'trace' => $frames,
            'previous' => $previous !== null && $depth < self::MAX_CAUSES ? self::toArray($previous, $depth + 1) : null,
        ];
    }

    /** The same as a text of lines, for a table or a page. */
    public static function toText(Throwable $thrown): string
    {
        $parts = [];
        for ($error = $thrown, $depth = 0; $error !== null && $depth <= self::MAX_CAUSES; $error = $error->getPrevious(), $depth++) {
            ['class' => $class, 'message' => $message, 'file' => $file, 'trace' => $frames] = self::toArray($error, self::MAX_CAUSES);
            $parts[] = implode("\n", ["{$class}: {$message} in {$file}", ...array_map(fn (int $i, string $frame): string => "#{$i} {$frame}", array_keys($frames), $frames)]);
        }

        return implode("\n\nCaused by ", $parts);
    }

    /** Without broken characters, and without the zero byte PHP puts into the name of an anonymous class: PostgreSQL ends a text there. */
    private static function readable(string $text): string
    {
        return str_replace("\0", ' ', mb_scrub($text, 'UTF-8'));
    }

    private static function withoutValues(Throwable $error): string
    {
        if ($error instanceof QueryException) {
            $driver = $error->getPrevious();

            return ($driver === null ? 'SQLSTATE['.$error->getCode().']' : self::firstLine($driver->getMessage())).' (SQL: '.$error->getSql().')';
        }
        if ($error instanceof PDOException) {
            // The framework wraps a failed statement again (DeadlockException) and copies its text, values included: ask the cause.
            for ($cause = $error->getPrevious(); $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof PDOException) {
                    return self::withoutValues($cause);
                }
            }

            return self::firstLine($error->getMessage());
        }

        return self::replaceIn($error->getMessage(), $error->getPrevious());
    }

    /** Puts the safe text in place of every message of a database error that $thrown or a cause behind it left in this text. */
    private static function replaceIn(string $text, ?Throwable $thrown): string
    {
        $safe = [];
        for ($error = $thrown; $error !== null; $error = $error->getPrevious()) {
            if ($error instanceof PDOException && $error->getMessage() !== '') {
                $safe[$error->getMessage()] = self::withoutValues($error);
            }
        }

        // strtr takes the longest message first and never looks into what it has put in.
        return strtr($text, $safe);
    }

    /**
     * What the database says itself. The values come behind the first line; only errors about a value itself (class 22) name it in
     * the first line. The framework's own addition, the statement, is cut off as well.
     */
    private static function firstLine(string $said): string
    {
        $line = explode("\n", $said, 2)[0];
        $line = (string) preg_replace('/ \((?:Connection|SQL): .*\z/s', '', $line);

        return preg_match('/\ASQLSTATE\[22\w{3}\]: [^:]*/', $line, $kind) === 1 ? $kind[0] : $line;
    }
}
