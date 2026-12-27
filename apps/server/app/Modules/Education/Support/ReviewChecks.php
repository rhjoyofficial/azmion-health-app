<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

/**
 * The six ticks of an approval (plan-WP-23 decision 14), words in `videos_common.check.<key>`. The row of the review keeps every
 * tick, and the database takes an approval only when all are true.
 */
final class ReviewChecks
{
    public const array KEYS = ['watched', 'advice', 'cure', 'advertising', 'people', 'language_topic'];

    /**
     * @param  array<array-key, mixed>  $given
     * @return list<string> what was not ticked
     */
    public static function missing(array $given): array
    {
        return array_values(array_filter(self::KEYS, fn (string $key): bool => ($given[$key] ?? null) !== true));
    }

    /**
     * @param  array<array-key, mixed>  $given
     * @return array<string, bool> exactly the six, for the row; anything else that was sent is dropped
     */
    public static function row(array $given): array
    {
        $row = [];
        foreach (self::KEYS as $key) {
            $row[$key] = ($given[$key] ?? null) === true;
        }

        return $row;
    }
}
