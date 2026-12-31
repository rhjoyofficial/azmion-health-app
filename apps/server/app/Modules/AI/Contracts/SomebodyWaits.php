<?php

declare(strict_types=1);

namespace App\Modules\AI\Contracts;

/**
 * Work that a person waits for (plan-WP-21): however it ends, something is written for them. Both are called inside the transaction that
 * ends the task, hold() before the row of the task is taken: what is held there comes first in the lock order.
 */
interface SomebodyWaits
{
    public function hold(string $subjectId): void;

    /** It ended without an answer. Called again for the same thing it does nothing. */
    public function unanswered(string $subjectId, string $jobId): void;
}
