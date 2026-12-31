<?php

declare(strict_types=1);

namespace App\Modules\AI\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\AI\Actions\Transcript\HearPiece;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** A piece of the recording was sealed. It carries the id alone. */
final class HearPieceJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public int $timeout = 55;

    public function __construct(public readonly string $pieceId)
    {
        $this->onQueue(QueueName::Ai->value);
    }

    public function handle(HearPiece $hear): void
    {
        $hear->handle($this->pieceId);
    }
}
