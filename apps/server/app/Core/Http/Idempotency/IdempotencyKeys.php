<?php

declare(strict_types=1);

namespace App\Core\Http\Idempotency;

use App\Core\Time\Clock;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * The idempotency_keys table, claimed atomically. INSERT ... ON CONFLICT DO NOTHING lets exactly one of two
 * concurrent first requests own a key; every later state change is a conditional UPDATE or DELETE that matches
 * the owner's random lock_token, so a request whose lock ran out cannot overwrite the request that took over.
 * locked_until only says how long the claim may run; it is never used to recognise the owner.
 *
 * response_body holds the answer encrypted, as one JSON string: an answer may carry health titles and signed
 * links, and this table is in every backup.
 */
final class IdempotencyKeys
{
    private const string TIME = 'Y-m-d H:i:s.uP';

    /** A row can vanish (released or pruned) between our INSERT and SELECT; try again a few times. */
    private const int ATTEMPTS = 3;

    public function __construct(private readonly Clock $clock) {}

    public function claim(string $userId, string $key, string $route, string $requestHashHex, int $keepHours, int $lockSeconds): Claim
    {
        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            $now = $this->clock->now();
            $nowText = $now->format(self::TIME);
            $lockedUntil = $now->addSeconds($lockSeconds)->format(self::TIME);
            $lockToken = (string) Str::uuid();
            $expiresAt = $now->addHours($keepHours)->format(self::TIME);

            $inserted = DB::selectOne(<<<'SQL'
                INSERT INTO idempotency_keys (user_id, key, route, request_hash, locked_until, lock_token, expires_at, created_at, updated_at)
                VALUES (?, ?, ?, decode(?, 'hex'), CAST(? AS timestamptz), CAST(? AS uuid), CAST(? AS timestamptz), CAST(? AS timestamptz), CAST(? AS timestamptz))
                ON CONFLICT (user_id, key) DO NOTHING
                RETURNING id
                SQL, [$userId, $key, $route, $requestHashHex, $lockedUntil, $lockToken, $expiresAt, $nowText, $nowText]);

            if ($inserted instanceof stdClass) {
                return Claim::run((string) $inserted->id, $lockToken);
            }

            $row = DB::selectOne(<<<'SQL'
                SELECT id,
                       request_hash = decode(?, 'hex') AS same_request,
                       response_status,
                       response_body::text AS response_body,
                       expires_at <= CAST(? AS timestamptz) AS expired,
                       (locked_until IS NOT NULL AND locked_until > CAST(? AS timestamptz)) AS running
                FROM idempotency_keys
                WHERE user_id = ? AND key = ?
                SQL, [$requestHashHex, $nowText, $nowText, $userId, $key]);

            if (! $row instanceof stdClass) {
                continue;
            }
            $rowId = (string) $row->id;

            if ($row->expired && ! $row->running) {
                // Past its window the key is free again, for any request (spec/05 1.6).
                if ($this->takeOverExpired($rowId, $route, $requestHashHex, $lockedUntil, $lockToken, $expiresAt, $nowText)) {
                    return Claim::run($rowId, $lockToken);
                }

                continue;
            }
            if (! $row->same_request) {
                return Claim::reused();
            }
            if ($row->response_status !== null) {
                return Claim::replay((int) $row->response_status, is_string($row->response_body) ? self::openBody($row->response_body) : null);
            }
            if ($row->running) {
                return Claim::inProgress();
            }
            // The first run ended without an answer and without releasing (process killed): its lock ran out,
            // so this retry of the same request takes over.
            if ($this->takeOverStale($rowId, $lockedUntil, $lockToken, $nowText)) {
                return Claim::run($rowId, $lockToken);
            }
        }

        return Claim::inProgress();
    }

    /**
     * The answer as it was sent. An object or a list is a row from before the encryption and stays as it is. What
     * cannot be decrypted (another APP_KEY) is an answer without a body: the request did run, so it is not an error.
     */
    private static function openBody(string $kept): ?string
    {
        $sealed = json_decode($kept);
        if (! is_string($sealed)) {
            return $kept;
        }

        try {
            return Crypt::decryptString($sealed);
        } catch (DecryptException) {
            return null;
        }
    }

    /** Store the final answer. False when the claim was lost (the lock ran out and another request took over). */
    public function complete(Claim $claim, int $status, ?string $jsonBody): bool
    {
        $sealed = $jsonBody === null ? null : json_encode(Crypt::encryptString($jsonBody), JSON_THROW_ON_ERROR);

        return DB::update(<<<'SQL'
            UPDATE idempotency_keys
            SET response_status = ?, response_body = CAST(? AS jsonb), locked_until = NULL, lock_token = NULL,
                updated_at = CAST(? AS timestamptz)
            WHERE id = ? AND lock_token = CAST(? AS uuid)
            SQL, [$status, $sealed, $this->clock->now()->format(self::TIME), $claim->rowId, $claim->lockToken]) === 1;
    }

    /** Forget an unanswered claim, so a retry with this key runs again. */
    public function release(Claim $claim): void
    {
        DB::delete(
            'DELETE FROM idempotency_keys WHERE id = ? AND response_status IS NULL AND lock_token = CAST(? AS uuid)',
            [$claim->rowId, $claim->lockToken],
        );
    }

    private function takeOverExpired(string $rowId, string $route, string $requestHashHex, string $lockedUntil, string $lockToken, string $expiresAt, string $now): bool
    {
        return DB::update(<<<'SQL'
            UPDATE idempotency_keys
            SET route = ?, request_hash = decode(?, 'hex'), response_status = NULL, response_body = NULL,
                locked_until = CAST(? AS timestamptz), lock_token = CAST(? AS uuid), expires_at = CAST(? AS timestamptz),
                created_at = CAST(? AS timestamptz), updated_at = CAST(? AS timestamptz)
            WHERE id = ? AND expires_at <= CAST(? AS timestamptz)
              AND (locked_until IS NULL OR locked_until <= CAST(? AS timestamptz))
            SQL, [$route, $requestHashHex, $lockedUntil, $lockToken, $expiresAt, $now, $now, $rowId, $now, $now]) === 1;
    }

    private function takeOverStale(string $rowId, string $lockedUntil, string $lockToken, string $now): bool
    {
        return DB::update(<<<'SQL'
            UPDATE idempotency_keys
            SET locked_until = CAST(? AS timestamptz), lock_token = CAST(? AS uuid), updated_at = CAST(? AS timestamptz)
            WHERE id = ? AND response_status IS NULL
              AND (locked_until IS NULL OR locked_until <= CAST(? AS timestamptz))
            SQL, [$lockedUntil, $lockToken, $now, $rowId, $now]) === 1;
    }
}
