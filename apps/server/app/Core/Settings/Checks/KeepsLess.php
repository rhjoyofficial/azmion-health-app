<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

/**
 * Whether a value makes the nightly deletion take more than now (plan-WP-25 decision 9): a shorter time in a `retention.*` setting, or a
 * higher number in its brake. Such a change waits for a second person. These settings are never planned for later (NotScheduled): one
 * person could take a plan away again, or bring a shorter time when nobody looks. So the value in force is all there is to compare with.
 */
final class KeepsLess
{
    public const string TIMES = 'retention.';

    private const string BRAKE = 'retention.brake_';

    public static function than(string $key, mixed $value, mixed $inForce): bool
    {
        if (! str_starts_with($key, self::TIMES) || ! is_int($value) || ! is_int($inForce)) {
            return false;
        }

        return str_starts_with($key, self::BRAKE) ? $value > $inForce : $value < $inForce;
    }
}
