<?php

declare(strict_types=1);

namespace App\Core\Ui;

/**
 * The words of a lang/json key with its `{name}` placeholders filled, exactly as the browser's t() fills them
 * (resources/js/kit/i18n/i18n.tsx): every given value as written, a placeholder without a value kept. Laravel's own
 * __($key, $replace) fills `:name` only, so it must never be given a replacement array for these texts
 * (LangPlaceholdersTest). A missing key comes back as the key, as __() does.
 */
final class Words
{
    /** @param  array<string, string|int|float>  $values */
    public static function get(string $key, array $values = []): string
    {
        $text = __($key);
        $text = is_string($text) ? $text : $key;

        return (string) preg_replace_callback(
            '/\{(\w+)\}/',
            static fn (array $match): string => array_key_exists($match[1], $values) ? (string) $values[$match[1]] : $match[0],
            $text,
        );
    }
}
