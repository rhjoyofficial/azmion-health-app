<?php

declare(strict_types=1);

namespace App\Core\Database\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * A PostgreSQL smallint[] or integer[] as a list of whole numbers: `{1,4}` is [1, 4].
 *
 * @implements CastsAttributes<list<int>|null, mixed>
 */
final class PgIntegers implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return list<int>|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if (! is_string($value)) {
            return null;
        }
        $inside = trim($value, '{}');

        return $inside === '' ? [] : array_map(intval(...), explode(',', $inside));
    }

    /** @param  array<string, mixed>  $attributes */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_array($value) || array_filter($value, static fn (mixed $number): bool => ! is_int($number)) !== []) {
            throw new InvalidArgumentException("{$key} is a list of whole numbers");
        }

        return '{'.implode(',', $value).'}';
    }
}
