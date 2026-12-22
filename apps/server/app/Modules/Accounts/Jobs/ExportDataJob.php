<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Builds the file of one "my data" export (plan-WP-08 decision 30), on the `reports` queue. Queued by MakeDataRequest
 * once the request has committed; it carries the export job id only.
 */
final class ExportDataJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $exportJobId)
    {
        $this->onQueue('reports');
    }

    public function handle(): void
    {
        // The file itself comes with the next commit of group D1 (the sections and the zip).
    }
}
