<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Room;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Enums\TriedReason;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\MayEnter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * "I wanted to come in and could not": no microphone, no network, a browser that cannot. It costs nobody money: a side that tried and was
 * never seen is not judged absent (plan-WP-16 decision 11). The word is the browser's own, so it decides for nobody's favour alone: the
 * office does.
 */
final class TellTried
{
    public function __construct(
        private readonly MayEnter $mayEnter,
        private readonly ConsultRows $rows,
        private readonly OpenSession $sessions,
        private readonly Clock $clock,
    ) {}

    public function handle(User $user, string $consultId, TriedReason $reason): void
    {
        $this->mayEnter->assert($user, Consult::query()->findOrFail($consultId));
        DB::transaction(function () use ($user, $consultId, $reason): void {
            $consult = $this->rows->lockForPresence($consultId);
            // Asked again on the locked row: the patient may have gone to another doctor while we waited.
            $role = $this->mayEnter->assert($user, $consult);
            if (! in_array($consult->status, ConsultStatus::OPEN, true)) {
                throw CallProblem::over();
            }
            $session = $this->sessions->handle($consult, $role);
            $place = $this->rows->participants($session->id)->firstWhere('user_id', $user->id);
            if ($place === null) {
                $id = strtolower((string) Str::uuid7());
                $place = new CallParticipant(['id' => $id, 'call_session_id' => $session->id, 'user_id' => $user->id, 'role' => $role->value, 'livekit_identity' => $id]);
            }
            $place->forceFill(['tried_at' => $this->clock->now(), 'tried_reason' => $reason->value])->save();
        }, 3);
    }
}
