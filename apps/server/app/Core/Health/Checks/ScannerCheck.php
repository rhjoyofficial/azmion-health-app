<?php

declare(strict_types=1);

namespace App\Core\Health\Checks;

use App\Core\Files\Scan\ScanAge;
use App\Core\Health\HealthCheck;
use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Can uploaded files be scanned (plan-WP-25 decision 25)? Only the workers reach the scanner, so a worker asks it every minute
 * (ScanWaitingFilesJob) and leaves what it said; here only that is read. Red means: files wait, nothing passes.
 */
final readonly class ScannerCheck implements HealthCheck
{
    /** The cache key: when a worker last had an answer, and when the signatures were made (Unix times). */
    public const string SEEN = 'files:scanner-seen';

    public const int KEPT_SECONDS = 3600;

    /** Three minutes: one missed look is no alarm. */
    private const int BELIEVED_SECONDS = 180;

    public function __construct(private ScanAge $age, private Clock $clock) {}

    public function name(): string
    {
        return 'scanner';
    }

    public function run(): void
    {
        $seen = Cache::get(self::SEEN);
        $at = is_array($seen) && is_int($seen['at'] ?? null) ? $seen['at'] : 0;
        if ($this->clock->now()->getTimestamp() - $at > self::BELIEVED_SECONDS) {
            throw new RuntimeException('the scanner of uploaded files has not answered a worker for three minutes: files wait');
        }
        if (($seen['sound'] ?? false) !== true) {
            throw new RuntimeException('the scanner says clean to what it did not read to the end: files wait (AlertExceedsMax in clamd.conf)');
        }
        if (! $this->age->mayJudge(CarbonImmutable::createFromTimestampUTC((int) ($seen['made'] ?? 0)))) {
            throw new RuntimeException('the signatures of the scanner are too old: files wait');
        }
    }
}
