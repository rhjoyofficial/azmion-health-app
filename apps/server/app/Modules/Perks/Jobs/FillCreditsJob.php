<?php

declare(strict_types=1);

namespace App\Modules\Perks\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Perks\Actions\FillCredits;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Every night: a finished consult that has no row yet begins to wait (plan-WP-14 decision 6). */
final class FillCreditsJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public function __construct()
    {
        $this->onQueue(QueueName::Reports->value);
    }

    public function handle(FillCredits $fill): void
    {
        $fill->handle();
    }
}
