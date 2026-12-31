<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Watching;

use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Core\Time\Clock;
use App\Modules\Calls\Enums\CopyKind;
use App\Modules\Calls\Enums\OpenFor;
use App\Modules\Calls\Enums\PieceStatus;
use App\Modules\Calls\Models\RecordingReplay;
use App\Modules\Calls\Models\RecordingReplayFile;
use App\Modules\Calls\Models\RecordingTrack;
use App\Modules\Calls\Support\JoinRoom;
use App\Modules\Calls\Support\OpenPiece;
use App\Modules\Calls\Support\PieceShut;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * Puts the film of ONE person together (plan-WP-16 decisions 30 to 32): lays the pieces into the locked container's folder, waits for its
 * sign, seals the film into `replay-cache`. The next person is the next run, so one call never holds the container for long.
 */
final class ComposeFilm
{
    /** After a second failure a person has to ask again. */
    public const int MAX_TRIES = 2;

    /** The joiner gives up before the job does (600), and the job before its connection takes it for lost (660). */
    private const int JOINER_SECONDS = 480;

    private const int LOOK_EVERY_MS = 250;

    public function __construct(
        private readonly JoinRoom $room,
        private readonly OpenPiece $open,
        private readonly FileStore $files,
        private readonly Clock $clock,
    ) {}

    /** @return 'busy'|'more'|'done' busy: come again later; more: another person is left */
    public function handle(string $copyId): string
    {
        /** @var 'busy'|'more'|'done' $answer */
        $answer = 'done';
        $isMine = $this->room->alone(function () use ($copyId, &$answer): void {
            $copy = RecordingReplay::query()->with('recording')->find($copyId);
            if ($copy === null || ! in_array($copy->status, ['queued', 'composing'], true)) {
                return;
            }
            $this->room->clear();
            if (! $this->room->isReady()) {
                // Nobody is there to do it. The copy keeps its place; ClearReplaysJob sends what is `queued` again every minute.
                $this->move($copy, ['status' => 'queued', 'updated_at' => $copy->updated_at]);

                return;
            }
            if (! $this->move($copy, ['status' => 'composing', 'updated_at' => $this->clock->now()])) {
                return;
            }
            $left = $this->peopleLeft($copy);
            if ($left->isNotEmpty()) {
                $why = $this->film($copy, (string) $left->keys()->first(), $left->firstOrFail());
                if ($why !== null) {
                    $answer = $this->failed($copy, $why);

                    return;
                }
            }
            if ($left->count() > 1) {
                $answer = 'more';

                return;
            }
            $this->move($copy, ['status' => RecordingReplayFile::query()->where('replay_id', $copy->id)->exists() ? 'ready' : 'failed', 'ready_at' => $this->clock->now()]);
        });

        return $isMine ? $answer : 'busy';
    }

    /** @return Collection<string, Collection<int, RecordingTrack>> the pieces of everybody whose film is missing, by person in the call */
    private function peopleLeft(RecordingReplay $copy): Collection
    {
        return RecordingTrack::query()->where('recording_id', $copy->recording_id)->where('status', PieceStatus::Complete->value)
            ->when($copy->kind === CopyKind::Sound->value, fn ($query) => $query->where('kind', 'audio'))
            ->whereNotIn('call_participant_id', RecordingReplayFile::query()->where('replay_id', $copy->id)->select('call_participant_id'))
            ->orderBy('offset_ms')->orderBy('piece_no')->get()->toBase()->groupBy(static fn (RecordingTrack $one): string => $one->call_participant_id);
    }

    /**
     * @param  Collection<int, RecordingTrack>  $pieces
     * @return string|null why it did not work
     */
    private function film(RecordingReplay $copy, string $participantId, Collection $pieces): ?string
    {
        $mark = "{$copy->id}-{$participantId}-{$copy->tries}";
        $starts = ['video' => [], 'audio' => []];
        try {
            foreach ($pieces as $piece) {
                $starts[$piece->kind][] = (int) $piece->offset_ms;
                $this->room->lay(($piece->kind === 'video' ? 'v' : 'a').count($starts[$piece->kind]), $this->open->bytes($piece->id, OpenFor::Replay));
            }
        } catch (PieceShut $shut) {
            return $shut->why;
        }
        $this->room->start($mark, $starts['video'], $starts['audio'], self::JOINER_SECONDS);
        $said = $this->waitFor($mark);
        if (preg_match('/^(\d{1,9}) (\d{1,9})$/D', $said, $found) !== 1) {
            return $said;
        }
        $film = $this->room->film();
        try {
            $file = $this->files->storeGenerated(ObjectPath::recordingCopy($copy->id, $participantId), $film, 'video/mp4');
        } finally {
            fclose($film);
        }
        $isKept = DB::transaction(function () use ($copy, $participantId, $file, $found): bool {
            // The recording may have been deleted, or shut, while the film was made.
            $row = RecordingReplay::query()->whereKey($copy->id)->lockForUpdate()->first();
            if ($row?->status !== 'composing') {
                return false;
            }
            RecordingReplayFile::query()->create([
                'replay_id' => $copy->id, 'call_participant_id' => $participantId, 'file_id' => $file->id, 'offset_ms' => (int) $found[1], 'duration_ms' => max(1, (int) $found[2]),
            ]);

            return true;
        }, 3);
        if (! $isKept) {
            $this->files->delete($file, 'the copy is not wanted any more');
        }

        return null;
    }

    private function waitFor(string $mark): string
    {
        $until = $this->clock->now()->addSeconds(self::JOINER_SECONDS + 10);
        do {
            $done = $this->room->sign('done', $mark) ?? $this->room->sign('failed', $mark);
            if ($done !== null) {
                return $done;
            }
            Sleep::for(self::LOOK_EVERY_MS)->milliseconds();
        } while ($this->clock->now()->lessThan($until));

        return 'no_answer';
    }

    /**
     * A copy that was dropped while its film was made stays dropped: its files are gone.
     *
     * @param  array<string, mixed>  $values
     */
    private function move(RecordingReplay $copy, array $values): bool
    {
        return RecordingReplay::query()->whereKey($copy->id)->whereIn('status', ['queued', 'composing'])->update($values) === 1;
    }

    /** @return 'busy'|'done' */
    private function failed(RecordingReplay $copy, string $why): string
    {
        $tries = $copy->tries + 1;
        Log::warning('A film for watching could not be put together', ['replay_id' => $copy->id, 'why' => $why, 'try' => $tries]);
        $this->move($copy, ['tries' => $tries, 'status' => $tries >= self::MAX_TRIES ? 'failed' : 'queued']);

        return $tries >= self::MAX_TRIES ? 'done' : 'busy';
    }
}
