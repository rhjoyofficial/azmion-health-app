<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Phone\BdPhone;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeCheck;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\CodePurpose;
use App\Modules\Foundation\Support\CodeSetCheck;
use App\Modules\Foundation\Support\OtpHasher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Check a phone code (plan-WP-07 decisions 5 and 7, R3, R5). The newest live code of the phone, purpose family and
 * the surface's audience (B-A2: a code sent for one surface never passes on a surface of another audience) is
 * compared in constant time; then ONE conditional UPDATE decides, so the database holds the rule under any race:
 * - wrong: `attempts + 1` only while `attempts < otp.max_attempts` and the code is open; the try that reaches the limit
 *   also voids the code (consumeStatement/countWrongStatement are the exact statements, used by the race test);
 * - right: `consumed_at` set only while the code is open, unexpired and under the limit: two requests with the same
 *   right code cannot both pass.
 * A failure is committed in its own transaction and RETURNED (never thrown), so the count survives the error (R5).
 * The answer is one message ("wrong or expired"); the tries left only on the patient side, and only when a live code
 * was there (R3). The flow (group C) reads CodeCheck::$purpose for the next step.
 */
final class VerifyCode
{
    public function __construct(
        private readonly OtpHasher $hasher,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  string  $phone  as typed or E.164 (from the session)
     * @param  string  $purpose  as asked when the code was requested
     * @param  CodePurpose|null  $serverPurpose  a server-only purpose (plan-WP-08 decision 14), never read from a request
     * @param  User|null  $askedBy  the health worker who asked for the code. The right code of somebody else is a wrong code here (plan-WP-24
     *                              decision 20): the same answer, one try less.
     *
     * @throws CodeProblem for a bad number or purpose (nothing is written then)
     */
    public function handle(string $phone, string $purpose, Surface $surface, string $code, ?CodePurpose $serverPurpose = null, ?User $askedBy = null): CodeCheck
    {
        $e164 = BdPhone::tryParse($phone) ?? throw CodeProblem::phoneInvalid();
        $asked = $serverPurpose ?? CodePurpose::forRequest($purpose, $surface) ?? throw CodeProblem::purposeNotAllowed();
        // DeliverCode never sends a PIN reset code to a staff surface (R1); its check is refused there too (B-A2).
        if ($asked === CodePurpose::PinReset && ! $surface->isPatientSide()) {
            throw CodeProblem::purposeNotAllowed();
        }
        $asked->assertAsker($askedBy?->id);
        $phoneHash = BlindIndex::of(BlindIndex::PHONE, $e164);
        $max = $this->settings->int('otp.max_attempts');
        $now = $this->clock->now();

        $live = $this->newestLive($phoneHash, $surface->audience(), $asked, $now);
        if ($live === null) {
            return CodeCheck::failed($e164, $phoneHash, null);
        }

        $right = preg_match('/^\d{6}$/', $code) === 1 && $this->hasher->check($live['id'], $code, $live['code_hash']) && $live['asked_by'] === $askedBy?->id;

        if ($right) {
            [$sql, $bindings] = self::consumeStatement($live['id'], $now, $max, $askedBy?->id);
            $consumed = DB::transaction(fn (): array => DB::select($sql, $bindings));

            return $consumed === []
                ? CodeCheck::failed($e164, $phoneHash, null)
                : CodeCheck::passed($e164, $phoneHash, CodePurpose::from($live['purpose']), $live['id']);
        }

        [$sql, $bindings] = self::countWrongStatement($live['id'], $now, $max);
        $counted = DB::transaction(fn (): array => DB::select($sql, $bindings));
        $attempts = $counted === [] ? null : (int) ((array) $counted[0])['attempts'];
        $triesLeft = $attempts === null || ! $surface->isPatientSide() ? null : max(0, $max - $attempts);

        return CodeCheck::failed($e164, $phoneHash, $triesLeft);
    }

    /**
     * Several codes of ONE step, checked together (decision 38, verifier round 2 N10: the two codes of a phone move).
     * All of them are spent in one transaction only when every one is right; otherwise none is spent, and each WRONG
     * one is counted on its own row (the same statement as handle(), committed, R5). A right code beside a wrong one
     * stays good for the next try: a typo in one box never burns the other code.
     *
     * @param  array<string, array{phone: string, purpose: string, code: string}>  $asked  field name => what was typed
     *
     * @throws CodeProblem for a bad number or purpose (nothing is written then)
     */
    public function handleTogether(Surface $surface, array $asked): CodeSetCheck
    {
        $max = $this->settings->int('otp.max_attempts');
        $now = $this->clock->now();
        $live = [];
        $right = [];
        foreach ($asked as $field => $one) {
            $e164 = BdPhone::tryParse($one['phone']) ?? throw CodeProblem::phoneInvalid();
            $purpose = CodePurpose::forRequest($one['purpose'], $surface) ?? throw CodeProblem::purposeNotAllowed();
            $row = $this->newestLive(BlindIndex::of(BlindIndex::PHONE, $e164), $surface->audience(), $purpose, $now);
            $live[$field] = $row['id'] ?? null;
            $right[$field] = $row !== null && preg_match('/^\d{6}$/', $one['code']) === 1
                && $this->hasher->check($row['id'], $one['code'], $row['code_hash']) && $row['asked_by'] === null;
        }

        if ($asked !== [] && ! in_array(false, $right, true)) {
            /** @var list<string> $ids */
            $ids = array_values(array_filter($live));

            return $this->consumeAll($ids, $now, $max) ? new CodeSetCheck(true) : new CodeSetCheck(false, dead: array_keys($asked));
        }

        // The wrong tries are counted in id order, like consumeAll() locks: inside a caller's transaction the row locks
        // stay until its commit, and one order for the code rows means two requests cannot deadlock on them.
        $toCount = [];
        foreach ($live as $field => $id) {
            if ($id !== null && ! $right[$field]) {
                $toCount[$field] = $id;
            }
        }
        asort($toCount);
        $attempts = [];
        foreach ($toCount as $field => $id) {
            [$sql, $bindings] = self::countWrongStatement($id, $now, $max);
            $counted = DB::transaction(fn (): array => DB::select($sql, $bindings));
            $attempts[$field] = $counted === [] ? null : (int) ((array) $counted[0])['attempts'];
        }

        // The answer keeps the order the fields were asked in.
        $wrong = [];
        $dead = [];
        foreach ($asked as $field => $one) {
            if ($live[$field] === null) {
                $dead[] = $field;

                continue;
            }
            if ($right[$field]) {
                continue;
            }
            $count = $attempts[$field];
            if ($count === null || $count >= $max) {
                $dead[] = $field;

                continue;
            }
            $wrong[$field] = $surface->isPatientSide() ? $max - $count : null;
        }

        return new CodeSetCheck(false, $wrong, $dead);
    }

    /**
     * Were these the codes a FINISHED step was passed with? For the second arrival of a step that already finished
     * (the same phone-move confirm sent twice, verifier round 3 R3-M1): for each field the newest code of that phone
     * and purpose must be one that was spent by its right code (not voided by wrong tries), and what was typed must
     * match it (constant time). Reads only: nothing is counted and nothing is spent, so it can never pass a step; the
     * caller uses it only to give a finished step the answer it already gave.
     *
     * @param  array<string, array{phone_hash: string, purpose: string, code: string}>  $asked  field name => the raw
     *                                                                                          32-byte blind index of the phone, the purpose, what was typed
     */
    public function sameAsSpent(Surface $surface, array $asked): bool
    {
        $max = $this->settings->int('otp.max_attempts');
        foreach ($asked as $one) {
            $purpose = CodePurpose::forRequest($one['purpose'], $surface);
            if ($purpose === null || preg_match('/^\d{6}$/', $one['code']) !== 1) {
                return false;
            }
            $family = $purpose->storedValues();
            $marks = implode(', ', array_fill(0, count($family), '?'));
            $row = DB::selectOne("SELECT id, code_hash, attempts, consumed_at IS NOT NULL AS spent FROM otp_codes
                WHERE phone_hash = ? AND audience = ? AND purpose IN ({$marks})
                ORDER BY created_at DESC, id DESC
                LIMIT 1", [Bytea::literal($one['phone_hash']), $surface->audience(), ...$family]);
            if (! is_object($row)) {
                return false;
            }
            $row = (array) $row;
            if ($row['spent'] !== true || (int) $row['attempts'] >= $max || ! $this->hasher->check((string) $row['id'], $one['code'], (string) $row['code_hash'])) {
                return false;
            }
        }

        return $asked !== [];
    }

    /**
     * Spend every code or none: the rows are locked first (in id order, so two requests cannot deadlock), and the
     * codes are spent only when all of them are still open.
     *
     * @param  list<string>  $ids
     */
    private function consumeAll(array $ids, CarbonImmutable $now, int $max): bool
    {
        sort($ids);
        $marks = implode(', ', array_fill(0, count($ids), '?'));
        $at = $now->format('Y-m-d H:i:s.uP');

        return DB::transaction(function () use ($ids, $marks, $at, $now, $max): bool {
            $open = DB::select("SELECT id FROM otp_codes
                WHERE id IN ({$marks}) AND consumed_at IS NULL AND expires_at > ? AND attempts < ?
                ORDER BY id FOR UPDATE", [...$ids, $at, $max]);
            if (count($open) !== count($ids)) {
                return false;
            }
            foreach ($ids as $id) {
                [$sql, $bindings] = self::consumeStatement($id, $now, $max);
                DB::select($sql, $bindings);
            }

            return true;
        });
    }

    /**
     * The right code, consumed at most once (decision 5), and only by whoever asked for it; null: a code of the number alone.
     *
     * @return array{0: string, 1: list<int|string|null>}
     */
    public static function consumeStatement(string $codeId, CarbonImmutable $now, int $maxAttempts, ?string $askedByUserId = null): array
    {
        $at = $now->format('Y-m-d H:i:s.uP');

        return ['UPDATE otp_codes SET consumed_at = ?, updated_at = ?
            WHERE id = ? AND consumed_at IS NULL AND expires_at > ? AND attempts < ? AND asked_by_user_id IS NOT DISTINCT FROM ?::uuid
            RETURNING id', [$at, $at, $codeId, $at, $maxAttempts, $askedByUserId]];
    }

    /**
     * One wrong try, never past the limit; the try that reaches it voids the code (decision 5).
     *
     * @return array{0: string, 1: list<int|string>}
     */
    public static function countWrongStatement(string $codeId, CarbonImmutable $now, int $maxAttempts): array
    {
        $at = $now->format('Y-m-d H:i:s.uP');

        return ['UPDATE otp_codes SET attempts = attempts + 1,
                consumed_at = CASE WHEN attempts + 1 >= ? THEN ?::timestamptz ELSE consumed_at END,
                updated_at = ?
            WHERE id = ? AND attempts < ? AND consumed_at IS NULL
            RETURNING attempts', [$maxAttempts, $at, $at, $codeId, $maxAttempts]];
    }

    /**
     * Spend every code still open that was sent to a number for one audience, whatever it was for: "sign out everywhere"
     * (review RW8D2, L-4), or a code read before it would let the same person in again after it. Rows in id order, under
     * the lock of the account.
     */
    public function voidAll(string $phoneHash, string $audience): void
    {
        $at = $this->clock->now()->format('Y-m-d H:i:s.uP');
        DB::update('UPDATE otp_codes SET consumed_at = ?, updated_at = ? WHERE id IN (
            SELECT id FROM otp_codes WHERE phone_hash = ? AND audience = ? AND consumed_at IS NULL ORDER BY id FOR UPDATE)',
            [$at, $at, Bytea::literal($phoneHash), $audience]);
    }

    /** @return array{id: string, code_hash: string, purpose: string, asked_by: ?string}|null */
    private function newestLive(string $phoneHash, string $audience, CodePurpose $asked, CarbonImmutable $now): ?array
    {
        $family = $asked->storedValues();
        $marks = implode(', ', array_fill(0, count($family), '?'));
        $at = $now->format('Y-m-d H:i:s.uP');

        $row = DB::selectOne("SELECT id, code_hash, purpose, asked_by_user_id FROM otp_codes
            WHERE phone_hash = ? AND audience = ? AND purpose IN ({$marks}) AND consumed_at IS NULL AND expires_at > ?
            ORDER BY created_at DESC, id DESC
            LIMIT 1", [Bytea::literal($phoneHash), $audience, ...$family, $at]);

        if (! is_object($row)) {
            return null;
        }
        $row = (array) $row;

        return ['id' => (string) $row['id'], 'code_hash' => (string) $row['code_hash'], 'purpose' => (string) $row['purpose'],
            'asked_by' => $row['asked_by_user_id'] === null ? null : (string) $row['asked_by_user_id']];
    }
}
