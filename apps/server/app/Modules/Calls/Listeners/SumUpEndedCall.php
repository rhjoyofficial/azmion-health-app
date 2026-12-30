<?php

declare(strict_types=1);

namespace App\Modules\Calls\Listeners;

use App\Modules\Calls\Actions\Numbers\SumUpNumbers;
use App\Modules\Calls\Events\ConsultCallEnded;

/** The call is over: its numbers are summed up (plan-WP-16 decision 18). */
final class SumUpEndedCall
{
    public function __construct(private readonly SumUpNumbers $sumUp) {}

    public function handle(ConsultCallEnded $event): void
    {
        $this->sumUp->handle($event->consultId);
    }
}
