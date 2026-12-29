<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Payments\Actions\Papers\MissingPapers;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/** Once a day, in one line: so many papers have no file since more than a day. RenderPaperJob goes on trying and says no more about them. */
final class CountLatePapersJob implements ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(MissingPapers $missing): void
    {
        $count = $missing->late();
        if ($count > 0) {
            Log::error('payments: papers have waited for their file for more than a day', ['count' => $count]);
        }
    }
}
