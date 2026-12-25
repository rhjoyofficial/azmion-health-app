<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Files\FilmBoxes;
use App\Core\Files\FilmRefused;
use App\Modules\Education\Models\HealthVideoRun;

/**
 * The two versions and the cover of one film, taken out of the folder of the cutter and looked at (plan-WP-23 decision 9). The cutter
 * said `done`; it may lie. What is given back are our own copies, and only those are stored.
 */
final readonly class FilmResults
{
    /** The cutter names the length in whole seconds, and a version may differ from the film by one. */
    private const int LENGTH_MAY_DIFFER_MS = 1500;

    /** A key picture every two seconds, and the last picture may stand a little longer. */
    private const int KEY_GAP_MS = 2100;

    private function __construct(
        public string $standard,
        public FilmBoxes $standardFilm,
        public string $lowData,
        public FilmBoxes $lowDataFilm,
        public string $cover,
    ) {}

    /**
     * @param  string  $private  an empty folder of this worker
     *
     * @throws FilmRefused
     */
    public static function take(FilmFolder $folder, FilmOrder $order, HealthVideoRun $run, string $private): self
    {
        $seconds = $run->seconds ?? throw new FilmRefused('Versions of a film without a length.');
        [$standard, $standardFilm] = self::version($folder, $order, 'standard', $seconds, $private);
        [$lowData, $lowDataFilm] = self::version($folder, $order, 'low_data', $seconds, $private);
        if (abs($standardFilm->milliseconds - $lowDataFilm->milliseconds) > 1000 || $standardFilm->hasSound !== $lowDataFilm->hasSound) {
            throw new FilmRefused('Two versions of two films.');
        }
        $cover = $folder->take('cover', $order->maxCoverBytes(), $private) ?? throw new FilmRefused('No cover.');

        return new self($standard, $standardFilm, $lowData, $lowDataFilm, $cover);
    }

    /**
     * @param  'standard'|'low_data'  $kind
     * @return array{string, FilmBoxes}
     *
     * @throws FilmRefused
     */
    private static function version(FilmFolder $folder, FilmOrder $order, string $kind, int $seconds, string $private): array
    {
        $copy = $folder->take($kind, $order->maxBytes($kind, $seconds), $private) ?? throw new FilmRefused("No plain file of an allowed size: {$kind}.");
        $stream = fopen($copy, 'rb') ?: throw new FilmRefused("Not readable: {$kind}.");
        try {
            $film = FilmBoxes::read($stream);
        } finally {
            fclose($stream);
        }
        if (abs($film->milliseconds - $seconds * 1000) > self::LENGTH_MAY_DIFFER_MS) {
            throw new FilmRefused("Another length than the film: {$kind}.");
        }
        if ($film->shortSide() > $order->shortSide($kind) || $film->keyGapMilliseconds > self::KEY_GAP_MS) {
            throw new FilmRefused("Not made as ordered: {$kind}.");
        }

        return [$copy, $film];
    }
}
