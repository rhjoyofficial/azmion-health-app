<?php

declare(strict_types=1);

namespace App\Modules\Calls\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Calls\Actions\Room\KeepTheLook;
use App\Modules\Calls\Models\CallSession;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Every 15 seconds (plan-WP-16 decision 10): is the call server there, was there a hole, is the door shut; then one job for each room
 * that is open or not deleted yet. It asks also when no room is open, because a no-show needs a good look even then.
 *
 * A run that waited longer than its turn is not made up for: the next one is there already.
 */
final class LookAtRoomsJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 25;

    public int $tries = 1;

    public function __construct()
    {
        $this->onQueue(QueueName::Calls);
    }

    public function handle(KeepTheLook $keep): void
    {
        // Without an answer the rooms are looked at all the same: an open one is a call that stands still now (row 12).
        $keep->handle(config()->string('services.livekit.node'));
        CallSession::query()->whereNull('closed_at')->orderBy('id')->select(['id', 'livekit_room'])->chunkById(200, function ($sessions): void {
            foreach ($sessions as $session) {
                LookAtRoomJob::dispatch($session->livekit_room);
            }
        });
    }
}
