<?php

declare(strict_types=1);

namespace App\Modules\Admin\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Modules\Admin\Actions\Quality\DrawSample;
use App\Modules\Admin\Actions\Quality\PassReviewOn;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Every night: open reviews that need another medical lead (PassReviewOn), then the quality sample of yesterday, and of the days before that still wait for a medical lead (DrawSample). */
final class DrawSampleJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    public int $tries = 1;

    public function __construct()
    {
        $this->onQueue(QueueName::Default);
    }

    public function handle(DrawSample $draw, PassReviewOn $passOn, Clock $clock): void
    {
        $passOn->all();
        for ($back = 1; $back <= DrawSample::DAYS_BACK; $back++) {
            $draw->handle($clock->now()->subDays($back));
        }
    }
}
