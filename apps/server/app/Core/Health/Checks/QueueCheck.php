<?php

declare(strict_types=1);

namespace App\Core\Health\Checks;

use App\Core\Health\HealthCheck;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use RuntimeException;

/**
 * Passes when at least one Horizon master supervisor is running (the same signal as `horizon:status`).
 */
final readonly class QueueCheck implements HealthCheck
{
    public function __construct(private MasterSupervisorRepository $supervisors) {}

    public function name(): string
    {
        return 'queue';
    }

    public function run(): void
    {
        if ($this->supervisors->all() === []) {
            throw new RuntimeException('No Horizon supervisor is running');
        }
    }
}
