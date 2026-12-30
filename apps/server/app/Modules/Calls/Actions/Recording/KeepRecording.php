<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Recording;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Calls\Enums\PieceStatus;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingTrack;
use App\Modules\Calls\Support\ConsentTalk;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\LiveKit\CallServerAway;
use App\Modules\Calls\Support\LiveKit\Recorder;
use App\Modules\Calls\Support\LiveKit\RecorderJob;
use App\Modules\Calls\Support\LiveKit\RoomView;
use App\Modules\Calls\Support\LiveKit\TrackThere;
use App\Modules\Calls\Support\PieceName;
use App\Modules\Calls\Support\PieceSteps;
use App\Modules\Calls\Support\RecorderNow;
use App\Modules\Calls\Support\RecordingClocks;
use App\Modules\Calls\Support\RecordingWish;
use App\Modules\Calls\Support\Sides;
use App\Modules\Calls\Support\StorageRoom;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * Makes the recorder fit the room (plan-WP-16 decisions 22, 23 and 26): each voice and each picture that should be recorded runs into
 * one file, each change of pieces overlaps, and whatever nobody asked for is stopped. It runs with every look, so a lost answer, a dead
 * recorder and a phone that connects anew are all made good by the next one.
 *
 * First our row, then the question to the recorder, then its answer into the row. Nothing is asked inside a transaction.
 */
final class KeepRecording
{
    /** Both pieces run this long side by side, so the join finds the seam. */
    private const int OVERLAP_SECONDS = 5;

    /** A second try comes at once, every later one after so long. */
    private const int TRY_AGAIN_SECONDS = 15;

    private const int ASK_EVERY_MS = 250;

    public function __construct(
        private readonly Recorder $recorder,
        private readonly RecordingWish $wish,
        private readonly StorageRoom $room,
        private readonly ConsultRows $rows,
        private readonly Sides $sides,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    public function handle(CallSession $session, Consult $consult, RoomView $view): RecorderNow
    {
        $isWished = $this->wish->kinds($consult, $session) !== [];
        $hasPieces = RecordingTrack::query()->where('call_session_id', $session->id)->whereIn('status', PieceStatus::open())->exists();
        if (! $isWished && ! $hasPieces) {
            return new RecorderNow(false, false);
        }
        try {
            $jobs = $this->recorder->jobs($session->livekit_room);
        } catch (CallServerAway) {
            // Nobody knows what runs: the next look asks again, and the wait of the two is counted from the first wish.
            $this->noteWish($session, $isWished);

            return new RecorderNow($isWished, false);
        }
        $hasRoom = $this->room->isEnough();
        [$start, $stop] = DB::transaction(fn (): array => $this->decide($session, $view, $jobs, $hasRoom), 3);
        $this->stop([...$stop, ...$this->nobodyAsked($jobs)]);
        $this->start($session, $start);
        if ($isWished && ($session->gate_opened_at === null || ConsentTalk::runs($session))) {
            $this->waitForSound($session, $view);
        }

        return new RecorderNow($isWished, $isWished && $this->soundRuns($session, $consult, $view));
    }

    /** Is this place in the room a job we asked for? Asked before a place is put out as a stranger. */
    public function isOurs(CallSession $session, string $jobId): bool
    {
        if (RecordingTrack::query()->where('call_session_id', $session->id)->where('egress_id', $jobId)->exists()) {
            return true;
        }
        // It came into the room before its answer came to us.
        foreach ($this->recorder->jobs($session->livekit_room) as $job) {
            if ($job->id === $jobId && $job->pieceId !== null) {
                return RecordingTrack::query()->whereKey($job->pieceId)->where('call_session_id', $session->id)->exists();
            }
        }

        return false;
    }

    /**
     * @param  list<RecorderJob>  $jobs
     * @return array{0: list<array{RecordingTrack, TrackThere}>, 1: list<string>} what to start, and the jobs to stop
     */
    private function decide(CallSession $seen, RoomView $view, array $jobs, bool $hasRoom): array
    {
        $at = $this->clock->now();
        $consult = $this->rows->lock($seen->consult_id);
        $session = $this->rows->openSession($consult->id);
        $kinds = $session?->id === $seen->id ? $this->wish->kinds($consult, $session) : [];
        $recording = $kinds === [] ? Recording::query()->where('consult_id', $consult->id)->lockForUpdate()->first() : $this->recording($consult, $kinds);
        if ($recording === null) {
            return [[], []];
        }
        $pieces = RecordingTrack::query()->where('call_session_id', $seen->id)->whereIn('status', PieceStatus::open())->orderBy('id')->lockForUpdate()->get();
        PieceSteps::follow($pieces, $jobs, $view, $at);
        $pieces = $pieces->filter(static fn (RecordingTrack $one): bool => in_array($one->status, PieceStatus::open(), true))->values();
        if ($pieces->contains('status', PieceStatus::Active->value) && $recording->status === 'not_recorded') {
            $recording->forceFill(['status' => 'recording', 'not_recorded_reason' => null])->save();
        }

        $start = $keep = [];
        if ($session !== null && $kinds !== []) {
            $session->forceFill(['recorder_asked_at' => $session->recorder_asked_at ?? $at])->save();
            foreach ($this->rows->participants($session->id)->where('connected', true) as $one) {
                foreach ($view->find($one->livekit_identity)->tracks ?? [] as $track) {
                    if (! in_array($track->kind, $kinds, true)) {
                        continue;
                    }
                    [$new, $kept] = $this->pieceOf($recording, $one, $track, $pieces, $hasRoom);
                    $start = $new === null ? $start : [...$start, [$new, $track]];
                    $keep = [...$keep, ...$kept];
                }
            }
        }
        // Sound before pictures: the gate waits for sound only (decision 25).
        usort($start, static fn (array $a, array $b): int => $a[1]->kind <=> $b[1]->kind);

        return [$start, array_values($pieces->reject(static fn (RecordingTrack $one): bool => in_array($one->id, $keep, true))->pluck('egress_id')->filter()->all())];
    }

    /**
     * @param  Collection<int, RecordingTrack>  $open
     * @return array{0: RecordingTrack|null, 1: list<string>} a new piece to begin, and the ids of the pieces that go on
     */
    private function pieceOf(Recording $recording, CallParticipant $one, TrackThere $track, Collection $open, bool $hasRoom): array
    {
        $at = $this->clock->now();
        $mine = $open->where('call_participant_id', $one->id)->where('track_sid', $track->sid)->sortBy('piece_no')->values();
        $newest = $mine->last();
        if ($newest !== null && ($newest->status !== PieceStatus::Active->value || $newest->next_piece_at === null || $newest->next_piece_at->greaterThan($at))) {
            // The one before it ends when both have the same seconds.
            $isLongEnough = $newest->status === PieceStatus::Active->value && $newest->started_at !== null && $newest->started_at->diffInSeconds($at) >= self::OVERLAP_SECONDS;

            return [null, $isLongEnough ? [$newest->id] : array_values($mine->pluck('id')->all())];
        }
        $kept = array_values($mine->pluck('id')->all());
        if (! $hasRoom || $this->hasJustFailed($one, $track)) {
            return [null, $kept];
        }
        $all = RecordingTrack::query()->where('call_participant_id', $one->id)->where('kind', $track->kind);
        $isFirst = ! (clone $all)->where('track_sid', $track->sid)->exists();
        $seconds = $this->settings->int('recordings.piece_minutes') * 60;
        $piece = RecordingTrack::query()->create([
            'recording_id' => $recording->id, 'call_session_id' => $one->call_session_id, 'call_participant_id' => $one->id, 'kind' => $track->kind,
            'piece_no' => (int) $all->max('piece_no') + 1, 'track_sid' => $track->sid, 'status' => PieceStatus::Asked->value,
            // A first piece ends anywhere in its second half, so the changes of a full hour do not fall together.
            'next_piece_at' => $at->addSeconds($isFirst ? random_int(intdiv($seconds, 2), $seconds) : $seconds),
            'created_at' => $at, 'updated_at' => $at,
        ])->refresh();

        return [$piece, [...$kept, $piece->id]];
    }

    private function hasJustFailed(CallParticipant $one, TrackThere $track): bool
    {
        $tried = RecordingTrack::query()->where('call_participant_id', $one->id)->where('track_sid', $track->sid)->orderByDesc('piece_no')->limit(2)->get(['status', 'created_at']);

        return $tried->count() === 2 && $tried->every('status', PieceStatus::Failed->value)
            && $tried->firstOrFail()->created_at->diffInSeconds($this->clock->now()) < self::TRY_AGAIN_SECONDS;
    }

    /** @param  list<'audio'|'video'>  $kinds */
    private function recording(Consult $consult, array $kinds): Recording
    {
        $at = $this->clock->now();
        DB::table('recordings')->insertOrIgnore([
            'consult_id' => $consult->id, 'mode' => in_array('video', $kinds, true) ? 'audio_video' : 'audio_only', 'status' => 'recording', 'started_at' => $at,
            // Until the call is over nobody knows its end; the job that keeps the time counts from there.
            'retention_until' => RecordingClocks::soundUntil($this->settings, $at), 'created_at' => $at, 'updated_at' => $at,
        ]);

        return Recording::query()->where('consult_id', $consult->id)->lockForUpdate()->firstOrFail();
    }

    private function noteWish(CallSession $session, bool $isWished): void
    {
        if ($isWished) {
            CallSession::query()->whereKey($session->id)->whereNull('recorder_asked_at')->update(['recorder_asked_at' => $this->clock->now()]);
        }
    }

    /** @param  list<array{RecordingTrack, TrackThere}>  $start */
    private function start(CallSession $session, array $start): void
    {
        foreach ($start as [$piece, $track]) {
            try {
                $jobId = $this->recorder->start($session->livekit_room, $track, PieceName::of($piece->id));
            } catch (CallServerAway $away) {
                if ($away->word !== '') {
                    // It said no. Without an answer the piece stays `asked`: the next look finds the job, or gives it up.
                    DB::transaction(fn () => $this->say($piece->id, static fn (RecordingTrack $row) => PieceSteps::failed($row, $away->isFull() ? 'recorder_full' : 'recorder_refused', $piece->created_at)));
                }

                continue;
            }
            DB::transaction(fn () => $this->say($piece->id, static fn (RecordingTrack $row) => $row->egress_id === null ? $row->forceFill(['egress_id' => $jobId])->save() : null));
        }
    }

    /** @param  callable(RecordingTrack): mixed  $say */
    private function say(string $pieceId, callable $say): void
    {
        $row = RecordingTrack::query()->whereKey($pieceId)->whereIn('status', PieceStatus::open())->lockForUpdate()->first();
        if ($row !== null) {
            $say($row);
        }
    }

    /** @param  list<string>  $jobIds */
    private function stop(array $jobIds): void
    {
        foreach (array_unique($jobIds) as $jobId) {
            try {
                $this->recorder->stop($jobId);
            } catch (CallServerAway) {
                // The next look asks again: the piece is still open in our rows.
            }
        }
    }

    /**
     * Jobs that write without a row that wants them: a second one for the same piece, or one somebody else began.
     *
     * @param  list<RecorderJob>  $jobs
     * @return list<string>
     */
    private function nobodyAsked(array $jobs): array
    {
        $running = array_filter($jobs, static fn (RecorderJob $job): bool => ! $job->hasEnded);
        if ($running === []) {
            return [];
        }
        $known = RecordingTrack::query()->whereIn('egress_id', array_map(static fn (RecorderJob $job): string => $job->id, $running))->pluck('egress_id')->all();
        $strange = array_values(array_diff(array_map(static fn (RecorderJob $job): string => $job->id, $running), $known));
        if ($strange !== []) {
            Log::warning('a recording nobody wants was stopped', ['jobs' => $strange]);
        }

        return $strange;
    }

    /** The gate waits for this, so it is asked four times a second and not left to a notice, which may be half a minute late. */
    private function waitForSound(CallSession $session, RoomView $view): void
    {
        $tries = intdiv($this->settings->int('recordings.track_wait_seconds') * 1000, self::ASK_EVERY_MS);
        for ($try = 0; $try < $tries && $this->isWaiting($session); $try++) {
            Sleep::for(self::ASK_EVERY_MS)->milliseconds();
            try {
                $jobs = $this->recorder->jobs($session->livekit_room);
            } catch (CallServerAway) {
                return;
            }
            DB::transaction(function () use ($session, $jobs, $view): void {
                $this->rows->lock($session->consult_id);
                $pieces = RecordingTrack::query()->where('call_session_id', $session->id)->where('status', PieceStatus::Asked->value)->orderBy('id')->lockForUpdate()->get();
                PieceSteps::follow($pieces, $jobs, $view, $this->clock->now());
            }, 3);
        }
    }

    private function isWaiting(CallSession $session): bool
    {
        return RecordingTrack::query()->where('call_session_id', $session->id)->where('kind', 'audio')->where('status', PieceStatus::Asked->value)->exists();
    }

    /** Every voice in the room runs into a file, and the voices of both sides are there or had their time to come. */
    private function soundRuns(CallSession $session, Consult $consult, RoomView $view): bool
    {
        $people = CallParticipant::query()->where('call_session_id', $session->id)->where('connected', true)->orderBy('id')->get();
        $voices = $people->mapWithKeys(static fn (CallParticipant $one): array => [
            $one->id => array_map(static fn (TrackThere $track): string => $track->sid, array_filter($view->find($one->livekit_identity)->tracks ?? [], static fn (TrackThere $track): bool => $track->kind === 'audio')),
        ]);
        $all = $voices->flatten()->unique()->values()->all();
        $running = RecordingTrack::query()->where('call_session_id', $session->id)->where('kind', 'audio')->where('status', PieceStatus::Active->value)->whereIn('track_sid', $all)->distinct()->count('track_sid');
        if ($all === [] || $running < count($all)) {
            return false;
        }
        $speaks = static fn (Collection $side): bool => $side->contains(static fn (CallParticipant $one): bool => ($voices[$one->id] ?? []) !== []);
        if ($speaks($this->sides->doctor($people)) && $speaks($this->sides->patient($people, $consult))) {
            return true;
        }
        // Somebody without a microphone does not hold up the call for good.
        $asked = CallSession::query()->whereKey($session->id)->firstOrFail()->recorder_asked_at;

        return $asked !== null && $asked->diffInSeconds($this->clock->now()) >= $this->settings->int('recordings.track_wait_seconds');
    }
}
