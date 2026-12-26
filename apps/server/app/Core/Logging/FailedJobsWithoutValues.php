<?php

declare(strict_types=1);

namespace App\Core\Logging;

use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Override;
use Throwable;

/** The table `failed_jobs`. It is written past the log and its allow-list, so the error text is made safe here (ErrorText). */
final class FailedJobsWithoutValues extends DatabaseUuidFailedJobProvider
{
    /**
     * @param  string  $connection
     * @param  string  $queue
     * @param  string  $payload
     * @param  Throwable  $exception
     */
    #[Override]
    public function log($connection, $queue, $payload, $exception): ?string
    {
        return parent::log($connection, $queue, $payload, new SafeFailure($exception));
    }
}
