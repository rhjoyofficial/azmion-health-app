<?php

declare(strict_types=1);

namespace App\Modules\Calls\Contracts;

/** What a complaint says about a recording (plan-WP-16 decisions 29 and 33). The Support module knows the complaints and binds this. */
interface ComplaintBasis
{
    /** The open case with which this login may hear the recording: with $caseId that one and no other, without it the oldest. */
    public function recordingBasis(string $userId, string $consultId, ?string $caseId = null): ?string;

    /** Until the case is closed the recording is not deleted. */
    public function keepsRecording(string $consultId): bool;
}
