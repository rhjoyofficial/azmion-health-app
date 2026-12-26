<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Settings\SettingsService;
use App\Modules\Education\Models\HealthVideoRun;
use App\Modules\Education\Settings\LowDataBelowStandard;
use App\Modules\Education\Settings\VersionsFitTheFolder;
use LogicException;

/**
 * What the cutter is told (plan-WP-23 decisions 6 and 8): twelve whole numbers, one a line, and nothing else, because the cutter
 * builds its commands from it. infra/local/film-cutter/cut.sh reads the same twelve in the same order.
 *
 * The order lies in the folder until the film is done, so the results are measured against the numbers they were made with, also when
 * a setting is changed meanwhile.
 */
final readonly class FilmOrder
{
    /** The short side of the small version (decision 8). */
    private const int LOW_DATA_SIDE = 360;

    /** No version is longer than this many times its short side; cut.sh has the same number. The widest cinema film has 2.8. */
    private const int LONGEST_SIDE = 3;

    private const int NUMBERS = 12;

    /** @param  list<int>  $numbers  as text() writes them */
    private function __construct(private array $numbers) {}

    public static function of(HealthVideoRun $run, SettingsService $settings): self
    {
        $side = $settings->int('videos.standard_max_height');
        $standard = LowDataBelowStandard::standardKbps($side) ?? throw new LogicException("no bitrate for {$side} points");

        return new self([
            self::number($run), $run->tries, $settings->int('videos.max_minutes') * 60, VersionsFitTheFolder::COVER_BYTES,
            $side, ...self::shares($standard, 96),
            self::LOW_DATA_SIDE, ...self::shares($settings->int('videos.low_data_kbps'), 48),
        ]);
    }

    /** Null when it is no order: PHP was killed while it wrote. */
    public static function parse(string $text): ?self
    {
        $isOne = preg_match('/^(?:(?:0|[1-9]\d{0,14})\n){'.self::NUMBERS.'}$/D', $text) === 1;

        return $isOne ? new self(array_map(intval(...), explode("\n", rtrim($text)))) : null;
    }

    public function text(): string
    {
        return implode("\n", $this->numbers)."\n";
    }

    /** "<run> <try>", the beginning of every sign. */
    public static function mark(HealthVideoRun $run): string
    {
        return self::number($run).' '.$run->tries;
    }

    public function isOf(HealthVideoRun $run): bool
    {
        return "{$this->numbers[0]} {$this->numbers[1]}" === self::mark($run);
    }

    /** @param  'standard'|'low_data'  $kind */
    public function shortSide(string $kind): int
    {
        return $this->numbers[$kind === 'standard' ? 4 : 8];
    }

    /**
     * With the short side also the most points a version can have.
     *
     * @param  'standard'|'low_data'  $kind
     */
    public function longSide(string $kind): int
    {
        return self::LONGEST_SIDE * $this->shortSide($kind);
    }

    /**
     * The highest level of H.264, times ten, that libx264 gives a version of these sides at 30 pictures a second (table A-1 of H.264: how
     * many blocks of 16 x 16 points a picture and a second may have). A higher one would only ask more of the player than we made.
     *
     * @param  'standard'|'low_data'  $kind
     */
    public function maxLevel(string $kind): int
    {
        return match (true) {
            $this->shortSide($kind) <= 360 => 31,
            $this->shortSide($kind) <= 720 => 40,
            default => 50,
        };
    }

    /** The largest this version may be. @param  'standard'|'low_data'  $kind */
    public function maxBytes(string $kind, int $seconds): int
    {
        return VersionsFitTheFolder::ceilingBytes($seconds, $this->numbers[$kind === 'standard' ? 7 : 11]);
    }

    public function maxCoverBytes(): int
    {
        return $this->numbers[3];
    }

    /** The cutter takes whole numbers only: the last 48 bits of the id, which are random. */
    private static function number(HealthVideoRun $run): int
    {
        return (int) hexdec(substr(str_replace('-', '', $run->id), -12));
    }

    /**
     * ffmpeg takes its numbers as an aim and not as a wall, so it gets 6 percent less than the ceiling, in steps of 25. With the first
     * settings: 2,250 and 96 of 2,500, 225 and 48 of 300 (measured, decision 8).
     *
     * @return array{int, int, int} kbps of the picture, of the sound, and the ceiling of both
     */
    private static function shares(int $ceiling, int $sound): array
    {
        $picture = intdiv($ceiling * 94, 100) - $sound;

        return [$picture >= 100 ? $picture - $picture % 25 : max($picture, 1), $sound, $ceiling];
    }
}
