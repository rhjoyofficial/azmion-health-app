<?php

declare(strict_types=1);

namespace App\Core\Logging;

use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Support\Facades\Date;
use Override;
use Throwable;

/** The table `failed_jobs`, whose error text holds no value of a row (DatabaseErrorText). It is written past the log and its allow-list. The insert is that of the parent. */
final class FailedJobsWithoutValues extends DatabaseUuidFailedJobProvider
{
    /**
     * @param  string  $connection
     * @param  string  $queue
     * @param  string  $payload
     * @param  Throwable  $exception
     */
    #[Override]
    public function log($connection, $queue, $payload, $exception): string
    {
        /** @var array{uuid: string} $job */
        $job = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        $this->getTable()->insert([
            'uuid' => $job['uuid'],
            'connection' => $connection,
            'queue' => $queue,
            'payload' => $payload,
            'exception' => (string) mb_convert_encoding(DatabaseErrorText::clean((string) $exception, $exception), 'UTF-8'),
            'failed_at' => Date::now(),
        ]);

        return $job['uuid'];
    }
}
