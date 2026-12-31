<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Modules\Calls\Enums\PieceStatus;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingTrack;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\LazyCollection;

/**
 * How far the recording of a consult is, as plain values, for whoever works with its sound (WP-20b).
 *
 * @phpstan-type Talk array{endedAt: CarbonImmutable|null, isSettled: bool, gapMs: int, sounds: list<array{id: string, isSealed: bool, fromMs: int, toMs: int}>}
 */
final class TalkFacts
{
    /** Of these nothing of the talk is left, or nothing ever was. */
    private const array NOTHING = ['not_recorded', 'failed', 'deleted'];

    /** @return Talk|null null: this talk was not recorded */
    public function of(string $consultId): ?array
    {
        $recording = Recording::query()->where('consult_id', $consultId)->whereNotIn('status', self::NOTHING)->whereNull('keep_from_ms')->first();
        if ($recording === null) {
            return null;
        }
        $sounds = RecordingTrack::query()->where('recording_id', $recording->id)->where('kind', 'audio')
            ->whereIn('status', [PieceStatus::Complete->value, ...PieceStatus::unfinished()])->orderBy('id')->get()
            ->map(static fn (RecordingTrack $one): array => ['id' => $one->id, 'isSealed' => $one->status === PieceStatus::Complete->value,
                'fromMs' => (int) $one->offset_ms, 'toMs' => (int) $one->offset_ms + (int) $one->duration_ms]);

        return [
            'endedAt' => Consult::query()->whereKey($consultId)->first(['id', 'ended_at'])?->ended_at, 'isSettled' => in_array($recording->status, ['ready', 'partial'], true),
            'gapMs' => $recording->gap_ms, 'sounds' => array_values($sounds->all()),
        ];
    }

    /**
     * The pieces of sound that lie there, of many consults in one question.
     *
     * @param  list<string>  $consultIds
     * @return array<string, list<string>> consult => pieces
     */
    public function sealedSounds(array $consultIds): array
    {
        $pieces = [];
        $rows = RecordingTrack::query()->toBase()->join('recordings', 'recordings.id', '=', 'recording_tracks.recording_id')->whereIn('recordings.consult_id', $consultIds)
            ->whereNotIn('recordings.status', self::NOTHING)->whereNull('recordings.keep_from_ms')
            ->where('recording_tracks.kind', 'audio')->where('recording_tracks.status', PieceStatus::Complete->value)->get(['recordings.consult_id', 'recording_tracks.id']);
        foreach ($rows as $row) {
            $pieces[(string) $row->consult_id][] = (string) $row->id;
        }

        return $pieces;
    }

    /**
     * Recorded consults whose call ended since then and that wait for their doctor to close them, read one by one (index consults_unclosed_index).
     *
     * @return LazyCollection<int, string>
     */
    public function endedSince(CarbonImmutable $since): LazyCollection
    {
        return Consult::query()->toBase()->where('status', 'ended')->where('ended_at', '>=', $since)
            ->whereExists(fn (Builder $q) => $q->from('recordings')->whereColumn('recordings.consult_id', 'consults.id')->whereNotIn('recordings.status', self::NOTHING))
            ->orderBy('ended_at')->select('id')->cursor()->map(static fn (object $row): string => (string) $row->id);
    }
}
