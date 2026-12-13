<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Phone\BdPhone;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeCheck;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\CodePurpose;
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
     *
     * @throws CodeProblem for a bad number or purpose (nothing is written then)
     */
    public function handle(string $phone, string $purpose, Surface $surface, string $code): CodeCheck
    {
        $e164 = BdPhone::tryParse($phone) ?? throw CodeProblem::phoneInvalid();
        $asked = CodePurpose::forRequest($purpose, $surface) ?? throw CodeProblem::purposeNotAllowed();
        // DeliverCode never sends a PIN reset code to a staff surface (R1); its check is refused there too (B-A2).
        if ($asked === CodePurpose::PinReset && ! $surface->isPatientSide()) {
            throw CodeProblem::purposeNotAllowed();
        }
        $phoneHash = BlindIndex::of(BlindIndex::PHONE, $e164);
        $max = $this->settings->int('otp.max_attempts');
        $now = $this->clock->now();

        $live = $this->newestLive($phoneHash, $surface->audience(), $asked, $now);
        if ($live === null) {
            return CodeCheck::failed($e164, $phoneHash, null);
        }

        $right = preg_match('/^\d{6}$/', $code) === 1 && $this->hasher->check($live['id'], $code, $live['code_hash']);

        if ($right) {
            [$sql, $bindings] = self::consumeStatement($live['id'], $now, $max);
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
     * The right code, consumed at most once (decision 5).
     *
     * @return array{0: string, 1: list<int|string>}
     */
    public static function consumeStatement(string $codeId, CarbonImmutable $now, int $maxAttempts): array
    {
        $at = $now->format('Y-m-d H:i:s.uP');

        return ['UPDATE otp_codes SET consumed_at = ?, updated_at = ?
            WHERE id = ? AND consumed_at IS NULL AND expires_at > ? AND attempts < ?
            RETURNING id', [$at, $at, $codeId, $at, $maxAttempts]];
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

    /** @return array{id: string, code_hash: string, purpose: string}|null */
    private function newestLive(string $phoneHash, string $audience, CodePurpose $asked, CarbonImmutable $now): ?array
    {
        $family = $asked->storedValues();
        $marks = implode(', ', array_fill(0, count($family), '?'));
        $at = $now->format('Y-m-d H:i:s.uP');

        $row = DB::selectOne("SELECT id, code_hash, purpose FROM otp_codes
            WHERE phone_hash = ? AND audience = ? AND purpose IN ({$marks}) AND consumed_at IS NULL AND expires_at > ?
            ORDER BY created_at DESC, id DESC
            LIMIT 1", [Bytea::literal($phoneHash), $audience, ...$family, $at]);

        if (! is_object($row)) {
            return null;
        }
        $row = (array) $row;

        return ['id' => (string) $row['id'], 'code_hash' => (string) $row['code_hash'], 'purpose' => (string) $row['purpose']];
    }
}
