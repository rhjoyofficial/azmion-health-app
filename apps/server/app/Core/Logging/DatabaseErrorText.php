<?php

declare(strict_types=1);

namespace App\Core\Logging;

use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

/**
 * The text of an error without the values of the database (plan-WP-12, T11). A write that fails names its values twice: Laravel
 * writes them into the statement, and PostgreSQL adds the whole row ("DETAIL: Failing row contains ..."). A reason, a name or an
 * answer about health would lie in the log and in `failed_jobs` in plain words. What is left is what a repair needs: the
 * code, the rule that was broken and the statement with its question marks.
 */
final class DatabaseErrorText
{
    /** This text with every message of a database error in it made safe: that of $thrown itself and of all that caused it. */
    public static function clean(string $text, ?Throwable $thrown): string
    {
        for ($error = $thrown; $error !== null; $error = $error->getPrevious()) {
            if ($error instanceof PDOException && $error->getMessage() !== '') {
                $text = str_replace($error->getMessage(), self::of($error), $text);
            }
        }

        return $text;
    }

    private static function of(PDOException $error): string
    {
        if ($error instanceof QueryException) {
            return self::firstLine((string) $error->getPrevious()?->getMessage()).' (SQL: '.$error->getSql().')';
        }

        return self::firstLine($error->getMessage());
    }

    /** The values come behind the first line. Only errors about a value itself (class 22) name it in the first line. */
    private static function firstLine(string $said): string
    {
        $line = explode("\n", $said, 2)[0];

        return preg_match('/\ASQLSTATE\[22\w{3}\]: [^:]*/', $line, $kind) === 1 ? $kind[0] : $line;
    }
}
