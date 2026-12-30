<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support\LiveKit;

use App\Modules\Calls\Support\PieceName;
use Carbon\CarbonImmutable;

/** Recorder over LiveKit Egress 1.16 (`StartEgress`, preset PASSTHROUGH: the bytes of the browser, not cut anew). */
final readonly class LiveKitRecorder implements Recorder
{
    private const array ENDED = ['EGRESS_COMPLETE', 'EGRESS_FAILED', 'EGRESS_ABORTED', 'EGRESS_LIMIT_REACHED'];

    /** Asked to stop when it stands still already. */
    private const array ALREADY_OVER = ['not_found', 'failed_precondition'];

    private const array GRANT = ['roomRecord' => true];

    private Twirp $calls;

    public function __construct(CallToken $tokens, string $url)
    {
        $this->calls = new Twirp($tokens, $url);
    }

    public function start(string $room, TrackThere $track, string $path): string
    {
        $said = $this->calls->ask('Egress', 'StartEgress', [
            'room_name' => $room,
            // Sound and picture in one file are refused with this preset (400, measured), so each track is a job of its own.
            'media' => $track->kind === 'video' ? ['video_track_id' => $track->sid] : ['audio' => ['routes' => [['track_id' => $track->sid]]]],
            'preset' => 'PASSTHROUGH',
            'outputs' => [['file' => ['filepath' => $path, 'disable_manifest' => true]]],
        ], self::GRANT);
        $id = $said['egress_id'] ?? null;

        return is_string($id) && $id !== '' ? $id : throw new CallServerAway('StartEgress: an answer without an id');
    }

    public function stop(string $jobId): void
    {
        $this->calls->ask('Egress', 'StopEgress', ['egress_id' => $jobId], self::GRANT, self::ALREADY_OVER);
    }

    public function jobs(string $room): array
    {
        $said = $this->calls->ask('Egress', 'ListEgress', ['room_name' => $room], self::GRANT);

        return array_values(array_filter(array_map(self::asked(...), Twirp::rows($said['items'] ?? null))));
    }

    /** @param  array<array-key, mixed>  $row */
    private static function asked(array $row): ?RecorderJob
    {
        if (! is_string($row['egress_id'] ?? null)) {
            return null;
        }
        $file = Twirp::rows($row['file_results'] ?? null)[0] ?? [];
        $name = is_string($file['filename'] ?? null) && $file['filename'] !== '' ? $file['filename'] : null;
        $problem = is_string($row['error'] ?? null) && $row['error'] !== '' ? $row['error'] : null;

        return new RecorderJob(
            $row['egress_id'],
            // The name we asked for stands in its question, also before it has a file.
            PieceName::idIn($name ?? (string) json_encode($row, JSON_UNESCAPED_SLASHES)),
            in_array($row['status'] ?? null, self::ENDED, true),
            // The file's own times, never those of the job: that one began earlier.
            self::at($file['started_at'] ?? null),
            self::at($file['ended_at'] ?? null),
            $name,
            $problem,
        );
    }

    /** Nanoseconds since 1970, as text; 0 or nothing: not yet. */
    private static function at(mixed $nanos): ?CarbonImmutable
    {
        return is_numeric($nanos) && (int) $nanos > 0 ? CarbonImmutable::createFromTimestampMsUTC(intdiv((int) $nanos, 1_000_000)) : null;
    }
}
