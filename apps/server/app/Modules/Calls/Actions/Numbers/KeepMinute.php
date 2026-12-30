<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Numbers;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallQualityStat;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\MayEnter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Keeps what a browser counted about its own line in one minute (plan-WP-16 decision 20). The place is looked up here, by the login; the
 * browser names none. A minute that is there already stays as it is. These numbers come from a browser: nothing about money or about who
 * was there may ever read them.
 */
final class KeepMinute
{
    public function __construct(private readonly MayEnter $mayEnter, private readonly SumUpNumbers $sumUp, private readonly Clock $clock) {}

    /** @param  array{bitrate_kbps: int|null, packet_loss_pm: int|null, rtt_ms: int|null, quality: string|null, video_on: bool}  $numbers */
    public function handle(User $user, string $consultId, CarbonImmutable $minute, array $numbers): void
    {
        $consult = Consult::query()->findOrFail($consultId);
        $this->mayEnter->assert($user, $consult);
        // Each room has its own place: the newest one this login had in that minute.
        $place = CallParticipant::query()->join('call_sessions as s', 's.id', '=', 'call_participants.call_session_id')
            ->where('s.consult_id', $consult->id)->where('call_participants.user_id', $user->id)
            ->where('call_participants.token_at', '<', $minute->addMinute()->format('Y-m-d H:i:s.uP'))
            ->orderByDesc('s.attempt_no')->value('call_participants.id') ?? throw new NotFoundHttpException;

        $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
        $isNew = CallQualityStat::query()->insertOrIgnore([
            'id' => (string) Str::uuid7(), 'minute' => $minute->format('Y-m-d H:i:sP'), 'call_participant_id' => $place, 'consult_id' => $consult->id,
            ...$numbers, 'created_at' => $now, 'updated_at' => $now,
        ]);
        if ($isNew === 1 && $consult->ended_at !== null) {
            $this->sumUp->handle($consult->id);
        }
    }
}
