<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Audit\AuditContext;
use App\Core\Database\Casts\Bytea;
use App\Core\Http\RateLimits;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The durable lock behind every PIN, authenticator and recovery-code check (plan-WP-07 decisions 12 and 13, R5,
 * R18, R26). Nothing lives in the cache: the rows in `auth_events` and the `users` lock columns are the truth, so a
 * lock survives a restart.
 *
 * How a check runs (each Action calls run() with its own work):
 * 1. lockUser(): a no-op UPDATE of the user row, which also returns its lock state. A second check of the same user
 *    waits here until the first commits (CLAUDE.md: a lock-only guard fails at REPEATABLE READ; an UPDATE makes the
 *    waiter get a serialization failure there, and run() retries once, R17). The UPDATE names a column that is not
 *    a key, see lockUser().
 * 2. refusal(): locked (`pin_locked_until` in the future: 423 `pin_locked` with the minutes left) or reset required
 *    (`pin_reset_required`: 423 `pin_reset_required` for a patient, `ask_admin` for anyone else, R1).
 * 3. The Action verifies, then recordFailure() or recordSuccess() in the same transaction, which commits; the Action
 *    throws its AuthProblem only afterwards (R5).
 *
 * Counting (R26): failures of the factor's family since the latest of (its last success, the end of the last lock,
 * the start of the window). PIN: `pin_failed`, success `pin_ok`, `pin.max_attempts` in `pin.lock_minutes`.
 * Authenticator and recovery codes: `totp_failed` + `recovery_failed`, success `second_step_ok`, the `two_factor`
 * limit (`rate_limits.two_factor` per_account [count, minutes] via RateLimits::accountPair(), 5 in 5 by default, R18). Reaching the count locks the account for
 * `pin.lock_minutes`. Every failure of either family in 24 hours (since the last reset) counts towards
 * `pin.daily_lock_attempts`, which sets `pin_reset_required`.
 */
final class SecondStepLock
{
    public const string PIN = 'pin';

    public const string TOTP = 'totp';

    public const string RECOVERY = 'recovery';

    public function __construct(
        private readonly Clock $clock,
        private readonly SettingsService $settings,
        private readonly AuditContext $context,
    ) {}

    /**
     * Runs $work in a transaction, retried once on a serialization failure or deadlock (R17). $work returns the
     * Action's outcome (committed); to refuse without writing anything it calls refuse(), which rolls back, so a
     * check waiting on the same user row is not made to fail by a refusal.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T|AuthProblem
     */
    public function run(Closure $work): mixed
    {
        try {
            return DB::transaction($work, 2);
        } catch (RefusedWithoutWriting $refused) {
            return $refused->problem;
        }
    }

    /** Ends the transaction of run() without writing: the outcome is $problem. */
    public function refuse(AuthProblem $problem): never
    {
        throw new RefusedWithoutWriting($problem);
    }

    /**
     * No-op UPDATE of the user row (takes its lock, waits for a check in flight) and its fresh lock state.
     *
     * What every caller gets: one holder at a time (a second lockUser, the lock trigger of user_two_factor and
     * user_roles, and any other UPDATE of this user row wait until the holder's transaction ends), and a new row
     * version, so a waiter at REPEATABLE READ is ended (40001) and run again with a fresh view (R17).
     *
     * What it does NOT do, on purpose (verifier round 4, R4-M1): stop other transactions from writing rows that
     * REFERENCE this user. A foreign-key check takes FOR KEY SHARE on the user row. The first form, `SET id = id`,
     * named the key column, and PostgreSQL then takes the full row lock (FOR UPDATE), which makes every such write
     * wait: a path that held a code row, a request row or a device row and then wrote an `auth_events`,
     * `phone_change_requests`, `auth_tickets` or `device_sessions` row closed a deadlock with the holder. `updated_at`
     * is no key column: the lock is FOR NO KEY UPDATE, which lets those checks through and keeps everything above.
     * UserRowLockTest holds both halves with two connections.
     */
    public function lockUser(string $userId): LockState
    {
        $row = DB::selectOne(
            'UPDATE users SET updated_at = updated_at WHERE id = ? RETURNING account_kind, pin_reset_required,
                to_char(pin_locked_until AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS pin_locked_until',
            [$userId],
        );
        if ($row === null) {
            throw new LogicException('lockUser: no such user');
        }

        return new LockState(
            accountKind: (string) $row->account_kind,
            resetRequired: (bool) $row->pin_reset_required,
            lockedUntil: $row->pin_locked_until === null ? null : CarbonImmutable::parse((string) $row->pin_locked_until)->utc(),
        );
    }

    /**
     * lockUser for the accounts of these kinds that hold a number, in id order, before a code to that number is looked at
     * (SignInFlow). One statement whether there is an account or not, so the time of an answer says nothing about it.
     *
     * @param  list<string>  $kinds
     */
    public function lockHolders(string $phoneHash, array $kinds): void
    {
        $marks = implode(', ', array_fill(0, count($kinds), '?'));
        DB::update("UPDATE users SET updated_at = updated_at WHERE id IN (
            SELECT id FROM users WHERE phone_hash = ? AND account_kind IN ({$marks}) ORDER BY id FOR NO KEY UPDATE)", [Bytea::literal($phoneHash), ...$kinds]);
    }

    /** Why the check may not run now, or null. */
    public function refusal(LockState $state): ?AuthProblem
    {
        if ($state->resetRequired) {
            return AuthProblem::resetRequired($state->accountKind);
        }

        $now = $this->clock->now();
        if ($state->lockedUntil !== null && $state->lockedUntil->greaterThan($now)) {
            $seconds = (int) $now->diffInSeconds($state->lockedUntil, true);

            return AuthProblem::pinLocked(max(1, intdiv($seconds + 59, 60)));
        }

        return null;
    }

    /** One wrong factor: the event row, then the short lock and the daily reset when their counts are reached. */
    public function recordFailure(User $user, string $factor): void
    {
        $now = $this->clock->now();
        $this->event($user->id, "{$factor}_failed", $factor, $now);

        [$events, $okEvent, $max, $windowMinutes] = $this->family($factor);
        $since = $this->latest([
            $this->lastEvent($user->id, [$okEvent]),
            $this->lockedUntil($user->id),
            $now->subMinutes($windowMinutes),
        ]);

        if ($this->countSince($user->id, $events, $since) >= $max) {
            $lockMinutes = $this->settings->int('pin.lock_minutes');
            DB::update('UPDATE users SET pin_locked_until = ?, updated_at = ? WHERE id = ?',
                [$this->time($now->addMinutes($lockMinutes)), $this->time($now), $user->id]);
            $this->event($user->id, 'pin_locked', $factor, $now);
            SecurityNotices::sendAfterCommit($user, 'security.pin_locked', ['m' => $lockMinutes]);
        }

        $dailySince = $this->latest([$this->lastEvent($user->id, ['pin_reset']), $now->subDay()]);
        if ($this->countSince($user->id, ['pin_failed', 'totp_failed', 'recovery_failed'], $dailySince) >= $this->settings->int('pin.daily_lock_attempts')) {
            DB::update('UPDATE users SET pin_reset_required = true, updated_at = ? WHERE id = ? AND NOT pin_reset_required',
                [$this->time($now), $user->id]);
        }
    }

    /** A right factor: the success row, from which the short-lock count starts again (R26). */
    public function recordSuccess(User $user, string $factor): void
    {
        $this->event($user->id, $factor === self::PIN ? 'pin_ok' : 'second_step_ok', $factor, $this->clock->now());
    }

    /**
     * Append one auth_events row, with the /24 (/48) network of this request's address and its device session (or
     * the device the event is about, for a revoke).
     */
    public function event(string $userId, string $event, ?string $factor, ?CarbonImmutable $at = null, ?string $deviceSessionId = null): void
    {
        DB::insert('INSERT INTO auth_events (user_id, event, factor, device_session_id, ip, occurred_at, created_at)
            VALUES (?, ?, ?, ?, ?::inet, ?, ?)', [
            $userId, $event, $factor, $deviceSessionId ?? $this->context->deviceSessionId(), IpPrefix::of($this->context->ip()),
            $this->time($at ?? $this->clock->now()), $this->time($this->clock->now()),
        ]);
    }

    /** A time for SQL with its microseconds (CLAUDE.md: the query builder drops them from a Carbon value). */
    public function time(CarbonImmutable $at): string
    {
        return $at->utc()->format('Y-m-d H:i:s.uP');
    }

    /** @return array{0: list<string>, 1: string, 2: int, 3: int} failure events, success event, count, window minutes */
    private function family(string $factor): array
    {
        if ($factor === self::PIN) {
            return [['pin_failed'], 'pin_ok', $this->settings->int('pin.max_attempts'), $this->settings->int('pin.lock_minutes')];
        }

        // The same typed read as the limiters (per_account part; a malformed value fails closed to 1 in 1 minute).
        [$count, $minutes] = RateLimits::accountPair('two_factor');

        return [['totp_failed', 'recovery_failed'], 'second_step_ok', $count, $minutes];
    }

    /** @param list<string> $events */
    private function lastEvent(string $userId, array $events): ?CarbonImmutable
    {
        $at = DB::scalar("SELECT to_char(max(occurred_at) AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"')
            FROM auth_events WHERE user_id = ? AND event = ANY(?::text[])", [$userId, $this->pgArray($events)]);

        return is_string($at) ? CarbonImmutable::parse($at)->utc() : null;
    }

    private function lockedUntil(string $userId): ?CarbonImmutable
    {
        $at = DB::scalar("SELECT to_char(pin_locked_until AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') FROM users WHERE id = ?", [$userId]);

        return is_string($at) ? CarbonImmutable::parse($at)->utc() : null;
    }

    /** @param list<string> $events */
    private function countSince(string $userId, array $events, CarbonImmutable $since): int
    {
        return (int) DB::scalar('SELECT count(*) FROM auth_events WHERE user_id = ? AND event = ANY(?::text[]) AND occurred_at > ?',
            [$userId, $this->pgArray($events), $this->time($since)]);
    }

    /** @param list<CarbonImmutable|null> $times */
    private function latest(array $times): CarbonImmutable
    {
        $latest = null;
        foreach ($times as $time) {
            if ($time !== null && ($latest === null || $time->greaterThan($latest))) {
                $latest = $time;
            }
        }

        return $latest ?? throw new LogicException('latest: no time');
    }

    /** @param list<string> $values plain words (event names), never user input */
    private function pgArray(array $values): string
    {
        return '{'.implode(',', $values).'}';
    }
}
