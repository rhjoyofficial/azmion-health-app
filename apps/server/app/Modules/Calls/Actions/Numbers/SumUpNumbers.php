<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Numbers;

use App\Modules\Calls\Models\CallDrop;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallQualityStat;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Support\ConsultRows;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * `consults.quality_summary` of a call that is over (plan-WP-16 decision 20): the middle of all minutes, the worst one, how many breaks,
 * and for how long at least one of doctor and patient sent sound without a picture. Under the lock of the consult: the end of the call
 * and a last minute that comes after it both write here, and the later one counts all rows.
 */
final class SumUpNumbers
{
    private const array WORDS = ['excellent', 'good', 'poor', 'lost'];

    public function __construct(private readonly ConsultRows $rows) {}

    public function handle(string $consultId): void
    {
        DB::transaction(function () use ($consultId): void {
            $consult = $this->rows->lock($consultId);
            if ($consult->ended_at === null) {
                return;
            }
            $sessions = CallSession::query()->select('id')->where('consult_id', $consult->id);
            // A doctor the patient of "a doctor now" went on from was in no call with them.
            $left = DB::table('call_participants')->select('id')->whereIn('call_session_id', $sessions)->where('removed_reason', CallParticipant::OTHER_DOCTOR);
            $consult->forceFill(['quality_summary' => $this->summary(
                CallQualityStat::query()->where('consult_id', $consult->id)->whereNotIn('call_participant_id', $left)->orderBy('minute')->orderBy('id')->get()->toBase(),
                CallDrop::query()->whereIn('call_session_id', $sessions)->count(),
                DB::table('call_participants')->whereIn('call_session_id', $sessions)->whereIn('role', ['doctor', 'patient', 'guardian'])->pluck('id')->all(),
            )])->save();
        }, 3);
    }

    /**
     * @param  Collection<int, CallQualityStat>  $minutes
     * @param  array<int, mixed>  $theTwo  the places of the doctor and of the patient's side
     * @return array<string, mixed>
     */
    private function summary(Collection $minutes, int $breaks, array $theTwo): array
    {
        $worst = $minutes->sortBy([
            fn (CallQualityStat $a, CallQualityStat $b): int => $this->rank($b) <=> $this->rank($a),
            fn (CallQualityStat $a, CallQualityStat $b): int => ($b->packet_loss_pm ?? 0) <=> ($a->packet_loss_pm ?? 0),
            fn (CallQualityStat $a, CallQualityStat $b): int => ($a->bitrate_kbps ?? PHP_INT_MAX) <=> ($b->bitrate_kbps ?? PHP_INT_MAX),
        ])->first();
        $quality = $this->middle($minutes->filter(fn (CallQualityStat $one): bool => $one->quality !== null)->map($this->rank(...)));

        return [
            'minutes' => $minutes->map(fn (CallQualityStat $one): int => $one->minute->getTimestamp())->unique()->count(),
            'kbps' => $this->middle($minutes->pluck('bitrate_kbps')),
            'lost' => $this->middle($minutes->pluck('packet_loss_pm')),
            'delay_ms' => $this->middle($minutes->pluck('rtt_ms')),
            'quality' => $quality === null ? null : self::WORDS[$quality],
            'breaks' => $breaks,
            'sound_only_seconds' => 60 * $minutes->filter(fn (CallQualityStat $one): bool => ! $one->video_on && in_array($one->call_participant_id, $theTwo, true))
                ->map(fn (CallQualityStat $one): int => $one->minute->getTimestamp())->unique()->count(),
            'worst' => $worst === null ? null : [
                'minute' => $worst->minute->toIso8601ZuluString(), 'kbps' => $worst->bitrate_kbps, 'lost' => $worst->packet_loss_pm, 'delay_ms' => $worst->rtt_ms, 'quality' => $worst->quality,
            ],
        ];
    }

    private function rank(CallQualityStat $one): int
    {
        return (int) array_search($one->quality ?? 'excellent', self::WORDS, true);
    }

    /**
     * The middle one of the values that are there, of an even count the lower of the two.
     *
     * @param  Collection<int, mixed>  $values
     */
    private function middle(Collection $values): ?int
    {
        $sorted = $values->filter(fn (mixed $one): bool => is_int($one))->sort()->values();

        return $sorted->isEmpty() ? null : (int) $sorted[intdiv($sorted->count() - 1, 2)];
    }
}
