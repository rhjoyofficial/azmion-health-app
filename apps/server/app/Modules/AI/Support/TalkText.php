<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

use App\Modules\AI\Models\TranscriptSegment;
use App\Modules\Calls\Support\ConsultFacts;
use App\Modules\Calls\Support\PieceFacts;

/**
 * The text of a call: the only class that writes it and deletes it. Call it with the consult held. A line names the piece it was heard in,
 * and its number is the number of the piece times 10,000 plus its place, so the same piece never stands there twice.
 *
 * @phpstan-import-type SoundPiece from PieceFacts
 *
 * @phpstan-type TalkLine array{startMs: int, endMs: int, text: string, language: string, sure: int}
 */
final class TalkText
{
    public const string AFTER_CALL = 'after_call';

    private const int A_PIECE = 10_000;

    private const int AT_ONCE = 200;

    /** The service takes no more; a talk of an hour has some hundred. */
    private const int MOST_LINES = 3000;

    public function __construct(private readonly PieceFacts $pieces, private readonly ConsultFacts $consults) {}

    /**
     * The lines of one piece, in the place of those it had. Two pieces of one voice share some seconds: a line whose middle lies in what
     * the earlier piece covers belongs to the earlier one, whichever of them was heard first. A piece nobody could hear covers nothing.
     *
     * @param  SoundPiece  $piece
     * @param  list<TalkLine>  $lines  their times count from the beginning of the piece
     */
    public function replace(array $piece, array $lines): void
    {
        TranscriptSegment::query()->where('recording_track_id', $piece['id'])->where('origin', self::AFTER_CALL)->delete();
        $before = $this->pieces->beside($piece, -1);
        $coveredTo = $before !== null && TranscriptSegment::query()->where('recording_track_id', $before['id'])->exists() ? $before['endMs'] : 0;
        $rows = [];
        foreach ($lines as $place => $line) {
            $start = $piece['offsetMs'] + $line['startMs'];
            $end = $piece['offsetMs'] + $line['endMs'];
            if ($start + $end < 2 * $coveredTo) {
                continue;
            }
            $rows[] = (new TranscriptSegment([
                'consult_id' => $piece['consultId'], 'call_session_id' => $piece['sessionId'], 'call_participant_id' => $piece['participantId'],
                'recording_track_id' => $piece['id'], 'speaker_side' => $piece['speaker'], 'origin' => self::AFTER_CALL, 'seq' => $piece['no'] * self::A_PIECE + $place + 1,
                'start_ms' => $start, 'end_ms' => $end, 'text_enc' => $line['text'], 'confidence_bp' => $line['sure'], 'language' => $line['language'],
            ]))->getAttributes();
        }
        foreach (array_chunk($rows, self::AT_ONCE) as $some) {
            TranscriptSegment::query()->insert($some);
        }
        $after = $rows === [] ? null : $this->pieces->beside($piece, 1);
        if ($after !== null) {
            TranscriptSegment::query()->where('recording_track_id', $after['id'])->where('origin', self::AFTER_CALL)
                ->whereRaw('start_ms + end_ms < ?', [2 * ($piece['offsetMs'] + $piece['durationMs'])])->delete();
        }
    }

    public function isThere(string $consultId): bool
    {
        return TranscriptSegment::query()->where('consult_id', $consultId)->where('origin', self::AFTER_CALL)->exists();
    }

    /**
     * The talk in its order, numbered from 1. The same lines get the same numbers, so what comes back with a number finds its line.
     *
     * @return list<array{n: int, id: string, speaker: string, text: string}>
     */
    public function lines(string $consultId): array
    {
        return array_values(TranscriptSegment::query()->where('consult_id', $consultId)->where('origin', self::AFTER_CALL)
            ->orderBy('start_ms')->orderBy('call_participant_id')->orderBy('seq')->limit(self::MOST_LINES)->get(['id', 'speaker_side', 'text_enc'])->values()
            ->map(static fn (TranscriptSegment $line, int $place): array => ['n' => $place + 1, 'id' => $line->id, 'speaker' => $line->speaker_side, 'text' => $line->text_enc])->all());
    }

    public function forget(string $consultId): void
    {
        TranscriptSegment::query()->where('consult_id', $consultId)->delete();
    }

    /** @return int how many lines went */
    public function forgetPerson(string $personId): int
    {
        return (int) TranscriptSegment::query()->whereIn('consult_id', $this->consults->idsOf($personId))->delete();
    }
}
