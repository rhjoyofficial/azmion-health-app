<?php

declare(strict_types=1);

namespace App\Core\Database\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * PostgreSQL one-dimensional `text[]` and `uuid[]` columns as PHP lists of strings
 * (spec/02: doctors.languages, slots.modes, queue_entries.declined_doctor_ids, danger_sign_checks.ticked_sign_ids).
 * Laravel has no array cast for PostgreSQL; its `array` cast is JSON, which these columns are not.
 *
 * Usage in a model: `'modes' => PgArray::class`. Elements are always quoted on write, so commas, quotes, braces
 * and the word NULL inside a value survive. A NULL element is refused: none of our array columns allows one.
 *
 * @implements CastsAttributes<list<string>|null, list<string>|null>
 */
final class PgArray implements CastsAttributes
{
    /** @param  array<string, mixed>  $attributes */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException("Column [{$key}] did not come back as a PostgreSQL array literal.");
        }

        return self::parse($value);
    }

    /** @param  array<string, mixed>  $attributes */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException("Column [{$key}] takes a list of strings.");
        }

        return self::literal($value);
    }

    /** @param  list<mixed>  $values */
    public static function literal(array $values): string
    {
        $quoted = array_map(static function (mixed $item): string {
            if (! is_string($item)) {
                throw new InvalidArgumentException('Array elements must be strings (NULL elements are not allowed).');
            }

            return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $item).'"';
        }, $values);

        return '{'.implode(',', $quoted).'}';
    }

    /** @return list<string> */
    public static function parse(string $literal): array
    {
        if (strlen($literal) < 2 || $literal[0] !== '{' || $literal[strlen($literal) - 1] !== '}') {
            throw new InvalidArgumentException('Not a PostgreSQL array literal.');
        }

        $body = substr($literal, 1, -1);
        $items = [];
        $length = strlen($body);
        $i = 0;

        while ($i < $length) {
            if ($body[$i] === '"') {
                $item = '';
                $i++;
                while ($i < $length && $body[$i] !== '"') {
                    if ($body[$i] === '\\' && $i + 1 < $length) {
                        $i++;
                    }
                    $item .= $body[$i];
                    $i++;
                }
                $i++; // closing quote
            } else {
                $end = strpos($body, ',', $i);
                $end = $end === false ? $length : $end;
                $item = substr($body, $i, $end - $i);
                if ($item === 'NULL') {
                    throw new InvalidArgumentException('NULL array elements are not allowed.');
                }
                $i = $end;
            }

            $items[] = $item;
            $i++; // the comma
        }

        return $items;
    }
}
