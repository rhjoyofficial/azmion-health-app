<?php

declare(strict_types=1);

namespace App\Core\Files\Scan;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use Carbon\CarbonImmutable;

/**
 * How long a word of the scanner holds. New harm gets its signature days after it came into the world, so a file that is handed out long after
 * is scanned again first (uploads.scan_again_days). And a scanner that learned nothing for days says "clean" to everything new
 * (uploads.scan_signatures_days). The smallest value of the first is larger than the largest of the second, else a file would never get clean.
 */
final readonly class ScanAge
{
    public function __construct(private SettingsService $settings, private Clock $clock) {}

    /** A file that was found clean with signatures of this moment or later is still clean. */
    public function stillGood(): CarbonImmutable
    {
        return $this->clock->now()->utc()->subDays($this->settings->int('uploads.scan_again_days'));
    }

    public function mayJudge(CarbonImmutable $madeAt): bool
    {
        return $madeAt->greaterThanOrEqualTo($this->clock->now()->subDays($this->settings->int('uploads.scan_signatures_days')));
    }
}
