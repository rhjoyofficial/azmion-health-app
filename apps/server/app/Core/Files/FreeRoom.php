<?php

declare(strict_types=1);

namespace App\Core\Files;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * How many bytes may still be stored: the smaller one of what the file store has left and what the folder of the films has left
 * (plan-WP-23 decision 4). Films share the store with prescriptions, so they ask here first; no other file does.
 *
 * The number of the store is a line of Garage's page /metrics. PHP holds the token of that page only, never the admin token.
 */
final class FreeRoom
{
    /** Tests write the answer here, as ['bytes' => int|null]. */
    public const string CACHE_KEY = 'files.free_room';

    private const string LINE = '/^garage_local_disk_avail\{volume="data"\} (\d+(?:\.\d+)?(?:[eE]\+?\d+)?)\s*$/m';

    /** The room of the store alone, for whoever keeps nothing in the folder of the films; ['bytes' => int|null] in tests too. */
    public const string STORE_KEY = 'files.free_room.store';

    private const string LAST_GOOD_KEY = 'files.free_room.store.last_good';

    /** So long the last good number counts when the store does not tell its numbers any more (plan-WP-16 decision 25). */
    private const int LAST_GOOD_SECONDS = 3600;

    private const int KEPT_SECONDS = 60;

    /** "Nobody knows" stops every upload, so it is asked again soon. */
    private const int UNKNOWN_KEPT_SECONDS = 10;

    /** Null when either room cannot be read. The caller then takes nothing: a guess could fill the disk. */
    public function bytes(): ?int
    {
        $kept = Cache::get(self::CACHE_KEY);
        if (is_array($kept) && array_key_exists('bytes', $kept)) {
            return $kept['bytes'];
        }

        $rooms = [$this->ofTheStore(), $this->ofTheFolder()];
        $bytes = in_array(null, $rooms, true) ? null : min($rooms);
        Cache::put(self::CACHE_KEY, ['bytes' => $bytes], $bytes === null ? self::UNKNOWN_KEPT_SECONDS : self::KEPT_SECONDS);

        return $bytes;
    }

    /**
     * What the store alone has left, for the recordings of calls: a call does not stop because one number could not be read, so the last
     * good one counts for an hour. Null after that: nobody knows.
     */
    public function inStore(): ?int
    {
        $kept = Cache::get(self::STORE_KEY);
        if (is_array($kept) && array_key_exists('bytes', $kept)) {
            return $kept['bytes'];
        }
        $now = $this->ofTheStore();
        if ($now !== null) {
            Cache::put(self::LAST_GOOD_KEY, $now, self::LAST_GOOD_SECONDS);
        }
        $last = $now ?? Cache::get(self::LAST_GOOD_KEY);
        $bytes = is_int($last) ? $last : null;
        Cache::put(self::STORE_KEY, ['bytes' => $bytes], $now === null ? self::UNKNOWN_KEPT_SECONDS : self::KEPT_SECONDS);

        return $bytes;
    }

    private function ofTheStore(): ?int
    {
        $token = (string) config('core.files.free_room.token');
        try {
            $answer = Http::connectTimeout(1)->timeout(2)->withoutRedirecting()
                ->when($token !== '', fn ($request) => $request->withToken($token))
                ->get(config()->string('core.files.free_room.metrics_url'));
        } catch (ConnectionException) {
            return null;
        }

        // Exactly one line: with two disks nobody can say here which one the next file goes to.
        return $answer->ok() && preg_match_all(self::LINE, $answer->body(), $found) === 1 ? self::whole($found[1][0]) : null;
    }

    private function ofTheFolder(): ?int
    {
        $folder = config()->string('core.films.folder').'/in';
        // The @: a folder that goes away between the two calls is "nobody knows" too, no error page.
        $free = is_dir($folder) ? @disk_free_space($folder) : false;

        return $free === false ? null : self::whole((string) $free);
    }

    /** Large numbers come as 1.2e+13. */
    private static function whole(string $number): int
    {
        if (ctype_digit($number) && strlen($number) < 19) {
            return (int) $number;
        }

        return (float) $number >= (float) PHP_INT_MAX ? PHP_INT_MAX : (int) (float) $number;
    }
}
