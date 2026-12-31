<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Modules\Calls\Enums\PieceStatus;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingTrack;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * How much of a talk is missing in its recording (plan-WP-16 decision 26), in milliseconds: every moment after the gate opened in which
 * something was sent and wanted, and no finished piece holds it. A moment that is missing for two people is missing once.
 */
final class RecordingGap
{
    /** Shorter than this between two pieces is rounding of clocks, not a hole. */
    private const int NOT_A_HOLE_MS = 500;

    public static function of(Recording $recording): int
    {
        $holes = [];
        $sessions = CallSession::query()->where('consult_id', $recording->consult_id)->whereNotNull('gate_opened_at')->get()->keyBy('id');
        $pieces = RecordingTrack::query()->where('recording_id', $recording->id)->whereNotNull('track_sid')->orderBy('piece_no')->get();
        foreach ($pieces->groupBy(static fn (RecordingTrack $one): string => $one->call_participant_id.' '.$one->track_sid) as $track) {
            $session = $sessions->get($track->firstOrFail()->call_session_id);
            if ($session?->gate_opened_at !== null) {
                $holes = [...$holes, ...self::holesOf($track, self::ms($session->gate_opened_at), self::ms($session->ended_at ?? $session->last_seen_at ?? $session->gate_opened_at))];
            }
        }
        sort($holes);
        $missing = $until = 0;
        foreach ($holes as [$from, $to]) {
            $missing += max(0, $to - max($from, $until));
            $until = max($until, $to);
        }

        return $missing;
    }

    /**
     * @param  Collection<int, RecordingTrack>  $track  the pieces of one track, also the ones that failed
     * @return list<array{int, int}>
     */
    private static function holesOf(Collection $track, int $from, int $to): array
    {
        // Sent since we first wanted it, and at least until the last piece of it ended or was given up.
        $from = max($from, self::ms($track->firstOrFail()->created_at));
        $to = min($to, (int) $track->map(static fn (RecordingTrack $one): int => self::ms($one->ended_at ?? $one->updated_at))->max());
        $holes = [];
        foreach ($track->where('status', PieceStatus::Complete->value)->sortBy('started_at') as $one) {
            $start = self::ms($one->started_at ?? $one->created_at);
            if ($start - $from >= self::NOT_A_HOLE_MS) {
                $holes[] = [$from, min($start, $to)];
            }
            $from = max($from, $start + (int) $one->duration_ms);
        }
        if ($to - $from >= self::NOT_A_HOLE_MS) {
            $holes[] = [$from, $to];
        }

        return array_values(array_filter($holes, static fn (array $hole): bool => $hole[1] > $hole[0]));
    }

    private static function ms(CarbonImmutable $at): int
    {
        return (int) $at->getPreciseTimestamp(3);
    }
}
