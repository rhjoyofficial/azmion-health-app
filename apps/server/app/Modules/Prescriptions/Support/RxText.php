<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

/**
 * A text of a lang/json folder in a language that is named, never read from the request: the signed words, the paper and the warnings
 * carry both languages. `{name}` is filled as App\Core\Ui\Words does.
 */
final class RxText
{
    /** @param  array<string, string>  $values */
    public static function in(string $locale, string $key, array $values = []): string
    {
        $text = __($key, [], $locale);

        return (string) preg_replace_callback(
            '/\{(\w+)\}/',
            static fn (array $match): string => $values[$match[1]] ?? $match[0],
            is_string($text) ? $text : $key,
        );
    }
}
