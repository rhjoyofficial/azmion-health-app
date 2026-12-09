<?php

declare(strict_types=1);

namespace App\Core\Health\Checks;

use App\Core\Health\HealthCheck;
use Illuminate\Support\Facades\Http;

/**
 * Proves the LiveKit call server answers on its HTTP port.
 */
final class CallServerCheck implements HealthCheck
{
    public function name(): string
    {
        return 'calls';
    }

    public function run(): void
    {
        Http::timeout(config()->integer('health.timeout_seconds'))
            ->get(config()->string('services.livekit.url'))
            ->throw();
    }
}
