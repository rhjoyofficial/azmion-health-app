<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Room;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Calls\Events\ConsultRingDeclined;
use App\Modules\Calls\Models\CallRing;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\MayEnter;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "I am coming" and "not now" (plan-WP-16, routes). Only for somebody who stands for the patient. The newest ring of the open room is
 * meant, also when its bell is over; the first answer stands, and "not now" ends the SMS too.
 */
final class AnswerRing
{
    public function __construct(private readonly MayEnter $mayEnter, private readonly ConsultRows $rows, private readonly Clock $clock) {}

    public function handle(User $user, string $consultId, bool $comes): void
    {
        $consult = Consult::query()->findOrFail($consultId);
        $role = $this->mayEnter->assert($user, $consult);
        if (! $this->mayEnter->isPatientSide($user, $role, $consult)) {
            throw new NotFoundHttpException;
        }
        $isDeclined = DB::transaction(function () use ($consultId, $comes): bool {
            $this->rows->lock($consultId);
            $session = $this->rows->openSession($consultId);
            $ring = $session === null ? null : CallRing::query()->where('call_session_id', $session->id)->orderByDesc('rung_at')->lockForUpdate()->first();
            if ($ring === null || $ring->answered_at !== null || $ring->declined_at !== null) {
                return false;
            }
            $now = $this->clock->now();
            $ring->forceFill([$comes ? 'answered_at' : 'declined_at' => $now, 'ended_at' => $ring->ended_at ?? $now])->save();

            return ! $comes;
        }, 3);
        if ($isDeclined) {
            ConsultRingDeclined::dispatch($consultId);
        }
    }
}
