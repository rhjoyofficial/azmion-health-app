<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Health\HealthCheck;
use App\Core\Time\Clock;
use App\Modules\Education\Models\HealthVideoRun;
use RuntimeException;

/**
 * The health page is red when the film cutter itself is ill (plan-WP-23 decision 7): a film has waited ten minutes, none is being
 * cut, and the cutter gives no sign of "nothing to do"; or it left more names behind than the clean-up may remove.
 */
final class FilmCutterCheck implements HealthCheck
{
    /** The clean-up after a film removes at most this many names. */
    public const int MAX_NAMES = 1000;

    private const int WAITED_MINUTES = 10;

    /** The cutter renews `idle` every few seconds; between two films it is away for about twelve. */
    private const int IDLE_IS_FRESH_SECONDS = 60;

    public function __construct(private readonly Clock $clock) {}

    public function name(): string
    {
        return 'film_cutter';
    }

    public function run(): void
    {
        $folder = config()->string('core.films.folder');
        if (self::holdsTooMany("{$folder}/out")) {
            throw new RuntimeException('The film cutter left too many files behind; they have to be removed by hand.');
        }

        $isWaiting = HealthVideoRun::query()->where('status', 'waiting')
            ->where('updated_at', '<', $this->clock->now()->subMinutes(self::WAITED_MINUTES))->exists();
        if ($isWaiting && ! HealthVideoRun::query()->active()->exists() && ! $this->isIdle("{$folder}/signs/idle")) {
            throw new RuntimeException('A film waits and the film cutter gives no sign.');
        }
    }

    private function isIdle(string $sign): bool
    {
        clearstatcache(true, $sign);

        return is_file($sign) && $this->clock->now()->getTimestamp() - (int) filemtime($sign) <= self::IDLE_IS_FRESH_SECONDS;
    }

    /** Counts names only, opens nothing, and stops at the first one too many. */
    private static function holdsTooMany(string $folder): bool
    {
        $names = is_dir($folder) ? opendir($folder) : false;
        if ($names === false) {
            return false;
        }
        for ($count = 0; $count <= self::MAX_NAMES + 2 && readdir($names) !== false; $count++);
        closedir($names);

        // "." and ".." are names too.
        return $count > self::MAX_NAMES + 2;
    }
}
