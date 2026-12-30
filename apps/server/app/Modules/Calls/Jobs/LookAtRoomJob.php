<?php

declare(strict_types=1);

namespace App\Modules\Calls\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Calls\Actions\Room\LookAtRoom;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Support\LiveKit\HookHint;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One look into one room, because a notice came or the 15 seconds are over (plan-WP-16 decisions 9 and 10). Ids and a time, nothing
 * else. It may run twice, late, or not at all: the next look makes it good, so it is not tried again.
 */
final class LookAtRoomJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $timeout = 25;

    public int $tries = 1;

    /** $left, $leftMs: the place a notice says has gone, and when (milliseconds). */
    public function __construct(private readonly string $room, private readonly ?string $left = null, private readonly ?int $leftMs = null)
    {
        $this->onQueue(QueueName::Calls);
    }

    public function handle(LookAtRoom $look): void
    {
        $id = CallSession::query()->where('livekit_room', $this->room)->value('id');
        if (is_string($id)) {
            $look->handle($id, $this->left === null || $this->leftMs === null ? null : new HookHint($this->left, CarbonImmutable::createFromTimestampMsUTC($this->leftMs)));
        }
    }
}
