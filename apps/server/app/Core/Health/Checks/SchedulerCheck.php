<?php

declare(strict_types=1);

namespace App\Core\Health\Checks;

use App\Core\Health\HealthCheck;
use App\Core\Time\Clock;
use RuntimeException;

/** Does the clock that starts our jobs still run? It touches a file at every minute (routes/console.php), in a folder that all parts share. */
final readonly class SchedulerCheck implements HealthCheck
{
    private const int BELIEVED_SECONDS = 180;

    public function __construct(private Clock $clock) {}

    public function name(): string
    {
        return 'scheduler';
    }

    public function run(): void
    {
        $sign = config()->string('health.watch.clock');
        clearstatcache(true, $sign);
        $at = is_file($sign) ? filemtime($sign) : false;
        if ($at === false || $this->clock->now()->getTimestamp() - $at > self::BELIEVED_SECONDS) {
            throw new RuntimeException('the clock of the jobs has given no sign for three minutes');
        }
    }
}
