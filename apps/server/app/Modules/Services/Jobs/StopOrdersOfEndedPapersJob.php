<?php

declare(strict_types=1);

namespace App\Modules\Services\Jobs;

use App\Modules\Services\Actions\StopOrdersOfPaper;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The orders of a prescription that has ended (plan-WP-22 decision 6): of one version as soon as it ends, and every ten minutes of all, for
 * what this module did not hear of.
 */
final class StopOrdersOfEndedPapersJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 55;

    public function __construct(public readonly ?string $versionId = null) {}

    public function handle(StopOrdersOfPaper $stop): void
    {
        $this->versionId === null ? $stop->all() : $stop->ofVersion($this->versionId);
    }
}
