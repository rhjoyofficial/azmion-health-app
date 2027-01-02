<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Office;

use App\Modules\Booking\Support\CallHeads;
use App\Modules\Calls\Models\CallDrop;
use App\Modules\Calls\Models\CallLookGap;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallQualityStat;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\CallStates;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * One consult for the office (plan-WP-16, routes): its rooms, who was in them by role, who tried and could not, the breaks, the holes of
 * our own look and the numbers of the lines. Roles and times, no name but the doctor's and no word that was said or written.
 */
final class ShowConsult
{
    public function __construct(private readonly CallHeads $heads, private readonly CallStates $states) {}

    /** @return array<string, mixed> OfficeConsultPage */
    public function handle(string $consultId): array
    {
        $consult = Consult::query()->findOrFail($consultId);
        $head = $this->heads->ofMany([$consult->booking_id])[$consult->booking_id];
        $sessions = CallSession::query()->where('consult_id', $consult->id)->orderBy('attempt_no')->get();
        $people = CallParticipant::query()->whereIn('call_session_id', $sessions->pluck('id'))->orderBy('joined_at')->orderBy('id')->get();
        $drops = CallDrop::query()->whereIn('call_session_id', $sessions->pluck('id'))->orderBy('dropped_at')->get()->groupBy('call_session_id');
        $roles = $people->pluck('role', 'id');

        return [
            'number' => $head['number'],
            'doctorName' => $head['doctorName'],
            'startsAt' => $head['startsAt']?->toIso8601ZuluString(),
            'status' => $consult->status,
            'startedAt' => $consult->started_at?->toIso8601ZuluString(),
            'endedAt' => $consult->ended_at?->toIso8601ZuluString(),
            'togetherSeconds' => $this->states->togetherSeconds($consult),
            'outcome' => $consult->service_outcome,
            'waitsForOffice' => WaitsForOffice::is($consult),
            'summary' => $this->summary($consult->quality_summary),
            'rooms' => $sessions->map(fn (CallSession $one): array => $this->room($one, $people->where('call_session_id', $one->id), $drops->get($one->id) ?? new Collection))->values()->all(),
            'holes' => $this->holes($sessions),
            'minutes' => CallQualityStat::query()->where('consult_id', $consult->id)->orderBy('minute')->orderBy('id')->get()->map(static fn (CallQualityStat $one): array => [
                'minute' => $one->minute->toIso8601ZuluString(), 'role' => $roles[$one->call_participant_id] ?? 'invitee', 'kbps' => $one->bitrate_kbps, 'lost' => $one->packet_loss_pm,
                'delayMs' => $one->rtt_ms, 'quality' => $one->quality, 'hasPicture' => $one->video_on,
            ])->all(),
        ];
    }

    /**
     * @param  Collection<int, CallParticipant>  $people
     * @param  Collection<int, CallDrop>  $drops
     * @return array<string, mixed> OfficeRoom
     */
    private function room(CallSession $session, Collection $people, Collection $drops): array
    {
        return [
            'attempt' => $session->attempt_no,
            'openedAt' => $session->created_at->toIso8601ZuluString(),
            'gateOpenedAt' => $session->gate_opened_at?->toIso8601ZuluString(),
            'endedAt' => $session->ended_at?->toIso8601ZuluString(),
            'endReason' => $session->end_reason,
            'togetherSeconds' => $session->together_seconds,
            'people' => $people->map(static fn (CallParticipant $one): array => [
                'role' => $one->role, 'joinedAt' => $one->joined_at?->toIso8601ZuluString(),
                // A doctor of "a doctor now" whose patient went on: their place ended there, seen or not.
                'leftAt' => ($one->left_at ?? ($one->removed_reason === CallParticipant::OTHER_DOCTOR ? $one->removed_at : null))?->toIso8601ZuluString(),
                'isReplaced' => $one->removed_reason === CallParticipant::OTHER_DOCTOR,
                'triedAt' => $one->tried_at?->toIso8601ZuluString(), 'triedReason' => $one->tried_reason,
            ])->values()->all(),
            'breaks' => $drops->map(static fn (CallDrop $one): array => [
                'party' => $one->party, 'at' => $one->dropped_at->toIso8601ZuluString(), 'backAt' => $one->reconnected_at?->toIso8601ZuluString(),
            ])->values()->all(),
        ];
    }

    /**
     * Times in which nobody looked: what happened in them is not known (decision 11).
     *
     * @param  Collection<int, CallSession>  $sessions
     * @return list<array{from: string, until: string|null}>
     */
    private function holes(Collection $sessions): array
    {
        $first = $sessions->first();
        $last = $sessions->last();
        if ($first === null || $last === null) {
            return [];
        }

        return array_values(CallLookGap::query()
            ->where(static fn (Builder $end) => $end->whereNull('ended_at')->orWhere('ended_at', '>', $first->created_at))
            ->when($last->ended_at !== null, static fn (Builder $gaps) => $gaps->where('started_at', '<', $last->ended_at))
            ->where(static fn (Builder $room) => $room->whereNull('call_session_id')->orWhereIn('call_session_id', $sessions->pluck('id')))
            ->orderBy('started_at')->orderBy('id')->limit(100)->get()
            ->map(static fn (CallLookGap $one): array => ['from' => $one->started_at->toIso8601ZuluString(), 'until' => $one->ended_at?->toIso8601ZuluString()])->all());
    }

    /**
     * @param  array<string, mixed>|null  $kept
     * @return array<string, mixed>|null OfficeSummary
     */
    private function summary(?array $kept): ?array
    {
        return $kept === null || ($kept['minutes'] ?? 0) === 0 ? null : [
            'kbps' => $kept['kbps'] ?? null, 'lost' => $kept['lost'] ?? null, 'delayMs' => $kept['delay_ms'] ?? null, 'quality' => $kept['quality'] ?? null,
            'breaks' => $kept['breaks'] ?? 0, 'soundOnlySeconds' => $kept['sound_only_seconds'] ?? 0, 'worstMinute' => $kept['worst']['minute'] ?? null, 'worstQuality' => $kept['worst']['quality'] ?? null,
        ];
    }
}
