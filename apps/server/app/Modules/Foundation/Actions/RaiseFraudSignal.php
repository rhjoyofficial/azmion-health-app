<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Database\Casts\Bytea;
use App\Core\Time\Clock;
use App\Modules\Foundation\Models\FraudSignal;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Puts one line on the list of misuse (spec/02 `fraud_signals`, FR-FND-12, plan-WP-25 decisions 21 to 23), and does nothing else to anybody.
 * `details` holds plain words and counts for whoever looks, never a phone, a NID or a name; `amount` is what was counted.
 *
 * One subject has one open line: found again, it counts `times` up and shows the new amount. What somebody decided is quiet until its day,
 * unless the amount grew by half since then: then a new line opens.
 */
final class RaiseFraudSignal
{
    public function __construct(private readonly Clock $clock) {}

    /**
     * @param  array<string, int|string|bool>  $details
     * @param  int  $amount  what was really counted, over some days: a rule that always says 1 never grows, and one decision would silence it
     * @param  string|null  $deviceHash  the mark of the device, raw bytes, when the subject is one
     * @return FraudSignal|null null: somebody decided about it, and it is quiet
     */
    public function handle(string $signal, string $subjectType, string $subjectId, int $score, array $details, int $amount, ?string $deviceHash = null): ?FraudSignal
    {
        if ($score < 0 || $score > 100) {
            throw new InvalidArgumentException('a fraud score is 0 to 100');
        }

        return DB::transaction(function () use ($signal, $subjectType, $subjectId, $score, $details, $amount, $deviceHash): ?FraudSignal {
            $now = $this->clock->now();
            // The decision takes the same row, so a line is never opened beside the decision that has just closed it.
            $last = FraudSignal::query()->where('signal', $signal)->where('subject_type', $subjectType)->where('subject_id', $subjectId)
                ->orderByDesc('created_at')->orderByDesc('id')->limit(1)->lockForUpdate()->first();
            if ($last !== null && $last->quiet_until?->greaterThan($now) === true && $amount * 2 < $last->amount * 3) {
                return null;
            }
            $at = $now->utc()->format('Y-m-d H:i:s.uP');
            $id = DB::scalar("INSERT INTO fraud_signals (signal, subject_type, subject_id, device_fingerprint_hash, score, details, status, amount, last_at, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, 'open', ?, ?, ?, ?)
                ON CONFLICT (signal, subject_type, subject_id) WHERE status = 'open' DO UPDATE SET times = fraud_signals.times + 1, amount = EXCLUDED.amount,
                    score = EXCLUDED.score, details = EXCLUDED.details, last_at = EXCLUDED.last_at, updated_at = EXCLUDED.updated_at
                RETURNING id", [$signal, $subjectType, $subjectId, $deviceHash === null ? null : Bytea::literal($deviceHash), $score,
                json_encode((object) $details, JSON_THROW_ON_ERROR), $amount, $at, $at, $at]);

            return FraudSignal::query()->where('id', $id)->sole();
        });
    }
}
