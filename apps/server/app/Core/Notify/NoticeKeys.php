<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\PgArray;
use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The same event told twice makes one notice (plan-WP-15 decision 3): whoever writes the key first, in the transaction of the
 * notice, writes the notice. The second one waits for that transaction and then finds the key there.
 *
 * Who sends names the thing in clear: `booking.confirmed:{booking}:{start}:{login}`. This class is the one place that makes a
 * stored key of it: the template stays readable, the whole becomes a keyed hash. So neither `notice_keys` nor `message_logs`
 * says whom it was about, and the key may stay after an erasure: the event does not go out a second time.
 */
final class NoticeKeys
{
    private const int KEEP_DAYS = 40;

    public function __construct(private readonly Clock $clock) {}

    /** @return string|null the stored key; null: it was told before, write nothing */
    public function claim(string $once): ?string
    {
        $key = self::sealed($once);
        $now = $this->clock->now();
        $format = 'Y-m-d H:i:s.uP';
        do {
            $isNew = DB::affectingStatement(
                'INSERT INTO notice_keys (key, created_at, keep_until) VALUES (?, ?, ?) ON CONFLICT (key) DO NOTHING',
                [$key, $now->format($format), $now->addDays(self::KEEP_DAYS)->format($format)],
            ) === 1;
            // Told before. The key is held to the end of this change, so a worker that is just ending the old message waits and
            // then asks once more whether it is true again (hold()). Freed between the two statements: it is told now.
        } while (! $isNew && DB::select('SELECT 1 FROM notice_keys WHERE key = ? FOR KEY SHARE', [$key]) === []);

        return $isNew ? $key : null;
    }

    /**
     * Which of these were not told yet, in one statement, for a clock that asks about many each minute. It claims nothing: whoever
     * writes the notice still asks claim().
     *
     * @param  list<string>  $onces
     * @return list<string>
     */
    public function untold(array $onces): array
    {
        $keys = array_map(self::sealed(...), $onces);
        $told = $keys === [] ? [] : array_column(DB::select('SELECT key FROM notice_keys WHERE key = ANY (?::text[])', [PgArray::literal($keys)]), 'key', 'key');

        return array_values(array_filter($onces, fn (string $once, int $place): bool => ! isset($told[$keys[$place]]), ARRAY_FILTER_USE_BOTH));
    }

    /** Waits for every change that has just been told "told before"; who ends a message as not true any more asks again after it. */
    public function hold(string $key): void
    {
        DB::select('SELECT 1 FROM notice_keys WHERE key = ? FOR UPDATE', [$key]);
    }

    /**
     * For something that comes back: this caller is the one whose turn it is, or it was somebody else's after $since. One statement on one
     * row, so of two at the same moment one gets it (race N14).
     */
    public function turn(string $once, CarbonImmutable $since): bool
    {
        $now = $this->clock->now();
        $format = 'Y-m-d H:i:s.uP';

        return DB::affectingStatement(
            'INSERT INTO notice_keys (key, created_at, keep_until) VALUES (?, ?, ?)
             ON CONFLICT (key) DO UPDATE SET created_at = excluded.created_at, keep_until = excluded.keep_until WHERE notice_keys.created_at <= ?',
            [self::sealed($once), $now->format($format), $now->addDays(self::KEEP_DAYS)->format($format), $since->format($format)],
        ) === 1;
    }

    public function lastTurn(string $once): ?CarbonImmutable
    {
        $at = DB::table('notice_keys')->where('key', self::sealed($once))->value('created_at');

        return is_string($at) ? CarbonImmutable::parse($at)->utc() : null;
    }

    /**
     * The message ended as "not true any more": when it becomes true again, it may be told again.
     *
     * @param  string  $key  the stored key, as claim() gave it and `message_logs.once_key` holds it
     */
    public function free(string $key): void
    {
        DB::table('notice_keys')->where('key', $key)->delete();
    }

    private static function sealed(string $once): string
    {
        if (preg_match('/\A([a-z][a-z0-9_.]{2,60}):./', $once, $word) !== 1) {
            throw new InvalidArgumentException('a key begins with the template and a colon, then says what it is about');
        }

        return $word[1].':'.bin2hex(BlindIndex::of(BlindIndex::NOTICE, $once));
    }
}
