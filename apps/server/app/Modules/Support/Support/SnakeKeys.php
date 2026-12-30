<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use Illuminate\Support\Str;

/** What a page gets, with the names the API uses: `lastAt` becomes `last_at`, at every depth. */
final class SnakeKeys
{
    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public static function of(array $values): array
    {
        $named = [];
        foreach ($values as $key => $value) {
            $named[is_string($key) ? Str::snake($key) : $key] = is_array($value) ? self::of($value) : $value;
        }

        return $named;
    }
}
