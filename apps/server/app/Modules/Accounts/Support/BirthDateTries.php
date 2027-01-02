<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Http\RateLimits;
use Illuminate\Support\Facades\RateLimiter;

/**
 * How many birth dates one login may try for one person (`rate_limits.birth_date_tries`). Whether a relation fits tells something about the
 * birth date of the holder (RelationshipAges), and a date can be saved and taken back, so the dates that were taken count like the refused
 * ones. The same date once more is no new one. It counts in the cache: a save that is undone stays counted.
 */
final class BirthDateTries
{
    private const string LIMITER = 'birth_date_tries';

    /**
     * Counts this date, and refuses it when it is one too many. From then on every date is refused until the time is over.
     *
     * @param  string  $actorId  the login that types the date
     * @param  string  $personId  whose date it is, or the holder whom a new dependant is measured against
     *
     * @throws AccountsProblem birth_date_limit (429)
     */
    public function count(string $actorId, string $personId, string $born): void
    {
        [$count, $minutes] = RateLimits::accountPair(self::LIMITER);
        $key = self::key($actorId, $personId);
        // No date in the name of a key.
        $date = $key.':'.hash_hmac('sha256', $born, (string) config('app.key'));
        $tried = RateLimiter::hit($date, $minutes * 60) === 1 ? RateLimiter::hit($key, $minutes * 60) : (int) RateLimiter::attempts($key);
        if ($tried > $count) {
            throw self::refusal($key);
        }
    }

    /**
     * For whoever counts the refused dates alone: nothing is answered any more once they are used up.
     *
     * @throws AccountsProblem birth_date_limit (429)
     */
    public function assertOpen(string $actorId, string $personId): void
    {
        $key = self::key($actorId, $personId);
        if ((int) RateLimiter::attempts($key) >= RateLimits::accountPair(self::LIMITER)[0]) {
            throw self::refusal($key);
        }
    }

    private static function key(string $actorId, string $personId): string
    {
        return self::LIMITER.":{$actorId}:{$personId}";
    }

    private static function refusal(string $key): AccountsProblem
    {
        return new AccountsProblem('birth_date_limit', 429, 'birth_date', ['h' => max(1, intdiv(RateLimiter::availableIn($key) + 3599, 3600))]);
    }
}
