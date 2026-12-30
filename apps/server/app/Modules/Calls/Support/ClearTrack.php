<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use RuntimeException;

/**
 * What a file of the recorder really is, read from its first and last bytes (plan-WP-16 decision 27): the name alone is not believed.
 * Sound is Opus in Ogg, a picture is MP4 (H.264) or WebM (VP8).
 */
final readonly class ClearTrack
{
    /** Opus counts 48,000 samples a second in Ogg, whatever was recorded. */
    private const int OPUS_PER_MS = 48;

    private const int TAIL = 131072;

    private function __construct(public string $extension, public string $mime, public ?int $durationMs) {}

    /**
     * @param  'audio'|'video'  $kind
     * @param  resource  $stream  it stands at its beginning again afterwards
     *
     * @throws RuntimeException something else lies there
     */
    public static function of(string $kind, $stream): self
    {
        rewind($stream);
        $head = (string) fread($stream, 64);
        $track = match (true) {
            $kind === 'audio' && str_starts_with($head, 'OggS') && str_contains($head, 'OpusHead') => new self('ogg', 'audio/ogg', self::oggMs($stream)),
            $kind === 'video' && substr($head, 4, 4) === 'ftyp' => new self('mp4', 'video/mp4', null),
            $kind === 'video' && str_starts_with($head, "\x1A\x45\xDF\xA3") => new self('webm', 'video/webm', null),
            default => throw new RuntimeException("the recorder wrote something that is no {$kind}"),
        };
        rewind($stream);

        return $track;
    }

    /**
     * The last page of an Ogg file says how many samples came before its end.
     *
     * @param  resource  $stream
     */
    private static function oggMs($stream): ?int
    {
        fseek($stream, 0, SEEK_END);
        $size = (int) ftell($stream);
        fseek($stream, max(0, $size - self::TAIL));
        $tail = (string) stream_get_contents($stream);
        $at = strrpos($tail, "OggS\0");
        if ($at === false || strlen($tail) < $at + 14) {
            return null;
        }
        /** @var array{1: int} $count */
        $count = unpack('P', substr($tail, $at + 6, 8));

        return $count[1] > 0 ? intdiv($count[1], self::OPUS_PER_MS) : null;
    }
}
