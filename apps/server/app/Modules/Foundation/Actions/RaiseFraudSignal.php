<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Time\Clock;
use App\Modules\Foundation\Models\FraudSignal;
use InvalidArgumentException;

/**
 * Puts one open row on the operations fraud list (spec/02 `fraud_signals`, FR-FND-12; plan-WP-08 decision 7 is its first
 * caller; the queue page is WP-25). `details` holds plain words and counts for the reviewer, never a phone, a NID or a
 * name.
 */
final class RaiseFraudSignal
{
    public function __construct(private readonly Clock $clock) {}

    /** @param  array<string, int|string|bool>  $details */
    public function handle(string $signal, string $subjectType, string $subjectId, int $score, array $details): FraudSignal
    {
        if ($score < 0 || $score > 100) {
            throw new InvalidArgumentException('a fraud score is 0 to 100');
        }
        $now = $this->clock->now();

        return FraudSignal::query()->create([
            'signal' => $signal,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'score' => $score,
            'details' => $details,
            'status' => 'open',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
