<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use Illuminate\Support\Facades\Cache;

/**
 * The stop at faults (plan-WP-20 decision 10): `ai.breaker_failures` faults of one capability in one minute, and nothing new is sent for
 * `ai.breaker_open_seconds`. Then ONE task tries; its fault stops everything again, its answer opens the way. The count lies in the
 * cache: when that is lost it starts at zero, which only means that a few tasks more are tried.
 */
final class Breaker
{
    /** Long after a stop the first task still goes alone. */
    private const int REMEMBERED_SECONDS = 86400;

    public function __construct(private readonly SettingsService $settings, private readonly Clock $clock) {}

    /** Only looks, for a page. */
    public function isStopped(string $capability): bool
    {
        return Cache::has("ai:stopped:{$capability}");
    }

    public function isClosedFor(string $capability): bool
    {
        if (Cache::has("ai:stopped:{$capability}")) {
            return true;
        }

        // After a stop one task goes first; the others wait until it has an answer, or until its time is over.
        return Cache::has("ai:was-stopped:{$capability}") && ! Cache::add("ai:first-try:{$capability}", true, $this->openSeconds());
    }

    public function fault(string $capability): void
    {
        $minute = intdiv($this->clock->now()->getTimestamp(), 60);
        $key = "ai:faults:{$capability}:{$minute}";
        Cache::add($key, 0, 120);
        $faults = (int) Cache::increment($key);
        if ($faults >= $this->settings->int('ai.breaker_failures') || Cache::has("ai:was-stopped:{$capability}")) {
            Cache::put("ai:stopped:{$capability}", true, $this->openSeconds());
            Cache::put("ai:was-stopped:{$capability}", true, self::REMEMBERED_SECONDS);
            Cache::forget("ai:first-try:{$capability}");
        }
    }

    public function answered(string $capability): void
    {
        foreach (['stopped', 'was-stopped', 'first-try'] as $what) {
            Cache::forget("ai:{$what}:{$capability}");
        }
    }

    private function openSeconds(): int
    {
        return $this->settings->int('ai.breaker_open_seconds');
    }
}
