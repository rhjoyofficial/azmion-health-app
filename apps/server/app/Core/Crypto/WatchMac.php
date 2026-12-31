<?php

declare(strict_types=1);

namespace App\Core\Crypto;

use RuntimeException;

/**
 * The code under which the cache remembers for one day that somebody watched a health video (plan-WP-23 decision 21). We count views, not
 * people: no table holds who watched, because a list of who watched the video about one illness says something about that person's health.
 *
 * The key is made from the application key, so neither the file of the cache alone nor the database can answer "did this person watch it".
 * The parts cannot run into one another: none of them holds the sign between them.
 */
final class WatchMac
{
    private const string PURPOSE = 'health-video-watch';

    /**
     * @param  'play'|'complete'  $event
     * @param  string  $day  the day in Dhaka, YYYY-MM-DD
     * @return string lowercase hex, 64 characters
     */
    public static function of(string $event, string $userId, string $videoId, string $day): string
    {
        $key = config('app.key');
        if (! is_string($key) || strlen($key) < 32) {
            throw new RuntimeException('APP_KEY is missing or too short.');
        }

        return hash_hmac('sha256', implode("\x1f", [$event, strtolower($userId), strtolower($videoId), $day]), hash_hkdf('sha256', $key, 32, self::PURPOSE));
    }
}
