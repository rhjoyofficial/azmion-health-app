<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Time\Clock;
use App\Core\Time\SystemClock;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the Core kit (WP-02). Each tool adds its own binding below, one block per tool, nothing else.
 */
final class CoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Time
        $this->app->singleton(Clock::class, SystemClock::class);
    }

    public function boot(): void
    {
        //
    }
}
