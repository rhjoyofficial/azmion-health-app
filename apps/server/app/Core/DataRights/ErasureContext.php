<?php

declare(strict_types=1);

namespace App\Core\DataRights;

/**
 * What a person section gets when it erases (plan-WP-08 decision 33): the run, so both halves of an erasure write one
 * job_run_id, the person, and the person's login when there is one (a dependant has none).
 */
final readonly class ErasureContext
{
    public string $personId;

    public ?string $userId;

    public function __construct(public ErasureRun $run, string $personId, ?string $userId)
    {
        $this->personId = strtolower($personId);
        $this->userId = $userId === null ? null : strtolower($userId);
    }
}
