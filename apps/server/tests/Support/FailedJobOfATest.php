<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Does what the test says. It carries nothing itself, as every job of the app carries no more than ids. */
final class FailedJobOfATest implements ShouldQueue
{
    use Queueable;

    /** @var Closure(): mixed */
    public static Closure $work;

    public function handle(): void
    {
        (self::$work)();
    }
}
