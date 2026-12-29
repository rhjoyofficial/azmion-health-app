<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Modules\Support\Jobs\RingAlarmJob;
use Carbon\CarbonImmutable;

/**
 * A danger word in something that somebody wrote to us (plan-WP-15 decision 22). Every hit counts for itself: it empties "seen", so the
 * case stands on top again and the alarm may ring again. What was written is never held back.
 */
final class Urgent
{
    public function __construct(private readonly DangerWords $words) {}

    /**
     * @param  CarbonImmutable  $at  the moment of the message: by it the page finds the line with the danger word
     * @return array{urgent_at?: CarbonImmutable, urgent_seen_at?: null, urgent_seen_by?: null} the columns to write; nothing: no danger word
     */
    public function columns(string $text, CarbonImmutable $at): array
    {
        return $this->words->in($text) ? ['urgent_at' => $at, 'urgent_seen_at' => null, 'urgent_seen_by' => null] : [];
    }

    /** Inside the transaction of the message; the job goes out after the commit. */
    public static function ring(): void
    {
        RingAlarmJob::dispatch()->afterCommit();
    }
}
