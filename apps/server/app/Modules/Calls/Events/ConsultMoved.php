<?php

declare(strict_types=1);

namespace App\Modules\Calls\Events;

use App\Core\Queues\QueueName;
use App\Modules\Calls\Models\Consult;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\DB;

/**
 * `consult.state_changed` on `private-consults.{id}` (plan-WP-16, "Live channels"): something about this call is different, ask again. The
 * state as a word and nothing else; the page asks /call/state for the rest, with its own rights.
 */
final class ConsultMoved implements ShouldBroadcast
{
    use Dispatchable;

    public string $queue = QueueName::Critical->value;

    public function __construct(public readonly string $consultId, public readonly string $status) {}

    /** Told when the transaction holds, never before. */
    public static function after(Consult $consult): void
    {
        $id = $consult->id;
        $status = $consult->status;
        DB::afterCommit(static fn () => self::dispatch($id, $status));
    }

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("consults.{$this->consultId}");
    }

    public function broadcastAs(): string
    {
        return 'consult.state_changed';
    }

    /** @return array{status: string} */
    public function broadcastWith(): array
    {
        return ['status' => $this->status];
    }
}
