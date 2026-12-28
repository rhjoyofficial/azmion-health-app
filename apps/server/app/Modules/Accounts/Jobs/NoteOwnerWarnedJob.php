<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Core\Audit\AuditLogger;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\MessageState;
use App\Core\Notify\Outbox;
use App\Core\Queues\QueueName;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\PhoneMoveNotices;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Writes on a number move when its owner was warned (plan-WP-08 decision 37, plan-WP-15 decision 1): the moment a service took the
 * text to the old number, read from the row of that text. The 24 hours before an approval count from it, so a text nobody took
 * starts no wait. It is told after each warning, and every five minutes it looks at all of them: a worker that died between
 * "sent" and this step, or a text that left only at its third try, loses nothing.
 */
final class NoteOwnerWarnedJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 200;

    /** @param  string|null  $requestId  null: every request that waits for it */
    public function __construct(public readonly ?string $requestId = null)
    {
        $this->onQueue(QueueName::Default);
    }

    public function handle(Outbox $outbox, AuditLogger $audit): void
    {
        PhoneChangeRequest::query()->where('method', 'support_check')->whereIn('status', ['pending', 'verified'])->whereNull('owner_warned_at')
            ->when($this->requestId !== null, fn ($open) => $open->whereKey($this->requestId))
            ->chunkById(self::AT_ONCE, function ($requests) use ($outbox, $audit): void {
                foreach ($requests as $request) {
                    $this->note($request, $outbox, $audit);
                }
            });
    }

    private function note(PhoneChangeRequest $request, Outbox $outbox, AuditLogger $audit): void
    {
        $text = $outbox->lastAbout(new MessageAbout('phone_move', $request->id), templateKey: $request->returns ? PhoneMoveNotices::RETURN_WARNING : PhoneMoveNotices::MOVE_WARNING);
        if ($text === null || $text->sent_at === null || ! MessageState::from($text->status)->handedOver()) {
            return;
        }
        $warnedAt = $text->sent_at->format('Y-m-d H:i:s.uP');
        DB::transaction(function () use ($request, $warnedAt, $audit): void {
            $first = PhoneChangeRequest::query()->whereKey($request->id)->whereIn('status', ['pending', 'verified'])->whereNull('owner_warned_at')
                ->update(['owner_warned_at' => $warnedAt]);
            if ($first === 1) {
                $audit->audit('phone_move.owner_warned', $request);
            }
        }, 2);
    }
}
