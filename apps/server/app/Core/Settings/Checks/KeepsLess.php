<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

/**
 * Whether a value makes the nightly deletion take more than before (plan-WP-25 decision 9): a shorter time in a `retention.*` setting,
 * or a higher number in its brake. Such a change waits for a second person and counts at once. It is compared with the value in force
 * and with every value saved for a later day, so a longer time is not undone unseen before it begins.
 */
final class KeepsLess
{
    private const string TIMES = 'retention.';

    private const string BRAKE = 'retention.brake_';

    /** @param  list<mixed>  $standing  the value in force and those saved for later */
    public static function than(string $key, mixed $value, array $standing): bool
    {
        $numbers = array_filter($standing, is_int(...));
        if (! str_starts_with($key, self::TIMES) || ! is_int($value) || $numbers === []) {
            return false;
        }

        return str_starts_with($key, self::BRAKE) ? $value > min($numbers) : $value < max($numbers);
    }
}
