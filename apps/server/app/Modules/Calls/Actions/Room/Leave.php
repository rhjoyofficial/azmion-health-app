<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Room;

use App\Core\Audit\AuditContext;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Calls\Events\ConsultMoved;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\LiveKit\CallServer;
use App\Modules\Calls\Support\LiveKit\CallServerAway;
use Illuminate\Support\Facades\DB;

/**
 * "Leave" of somebody who is in the call: out at once, not after the 20 seconds in which LiveKit waits for a phone. The doctor may leave
 * this way too; the consult goes on and the breaks are judged by the look. A new token brings the person back.
 * Only the device that has the place can leave it: a late word of the other one throws nobody out.
 */
final class Leave
{
    public function __construct(private readonly ConsultRows $rows, private readonly CallServer $server, private readonly AuditContext $context, private readonly Clock $clock) {}

    public function handle(User $user, string $consultId): void
    {
        $gone = DB::transaction(function () use ($user, $consultId): ?array {
            $consult = $this->rows->lock($consultId);
            $session = $this->rows->openSession($consultId);
            $place = $session === null ? null : $this->rows->participants($session->id)->firstWhere('user_id', $user->id);
            if ($session === null || $place === null || $place->removed_at !== null || $place->device_session_id !== $this->context->deviceSessionId()) {
                return null;
            }
            $now = $this->clock->now();
            $place->forceFill(['connected' => false, 'left_at' => $place->joined_at === null ? null : ($place->left_at ?? $now), 'removed_at' => $now, 'removed_reason' => 'left'])->save();
            ConsultMoved::after($consult);

            return [$session->livekit_room, $place];
        }, 3);
        if ($gone === null) {
            return;
        }
        [$room, $place] = $gone;
        /** @var CallParticipant $place */
        try {
            $this->server->remove($room, $place->livekit_identity);
        } catch (CallServerAway) {
            // The look finds the place with `removed_at` still there and asks again.
        }
    }
}
