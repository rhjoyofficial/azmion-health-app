<?php

declare(strict_types=1);

namespace App\Core\Health\Checks;

use App\Core\Health\HealthCheck;
use App\Core\Health\TcpProbe;

/**
 * Proves the Reverb WebSocket server is listening.
 */
final class RealtimeCheck implements HealthCheck
{
    public function name(): string
    {
        return 'realtime';
    }

    public function run(): void
    {
        TcpProbe::open(
            config()->string('broadcasting.connections.reverb.options.host'),
            (int) config('broadcasting.connections.reverb.options.port'),
            (float) config()->integer('health.timeout_seconds'),
        );
    }
}
