<?php

declare(strict_types=1);

namespace App\Core\Health\Checks;

use App\Core\Health\HealthCheck;
use App\Core\Time\Clock;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Does the AI service answer (plan-WP-20)? Only the workers stand in its network, the web server that runs this check has no way to it. So
 * a worker asks it at every minute (AI module, AiWatchman) and leaves the time of a rightly signed answer; here only that time is read.
 */
final class AiServiceCheck implements HealthCheck
{
    /** The cache key: a Unix time. */
    public const string ANSWERED_AT = 'ai:answered-at';

    /** Three minutes: one missed look is no alarm. */
    private const int BELIEVED_SECONDS = 180;

    public function __construct(private readonly Clock $clock) {}

    public function name(): string
    {
        return 'ai';
    }

    public function run(): void
    {
        if (! $this->hasAnswered()) {
            throw new RuntimeException('the AI service has not answered a worker for three minutes');
        }
    }

    public function hasAnswered(): bool
    {
        $at = Cache::get(self::ANSWERED_AT);

        return is_numeric($at) && $this->clock->now()->getTimestamp() - (int) $at <= self::BELIEVED_SECONDS;
    }
}
