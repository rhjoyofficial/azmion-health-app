<?php

declare(strict_types=1);

namespace App\Core\Logging;

use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Repositories\RedisJobRepository;
use Override;
use Throwable;

/** What Horizon keeps of a failed job in Valkey for its page (config/horizon.php, trim: 7 days), with a safe error text (ErrorText). */
final class HorizonJobsWithoutValues extends RedisJobRepository
{
    /**
     * @param  Throwable  $exception
     * @param  string  $connection
     * @param  string  $queue
     */
    #[Override]
    public function failed($exception, $connection, $queue, JobPayload $payload): void
    {
        parent::failed(new SafeFailure($exception), $connection, $queue, $payload);
    }
}
