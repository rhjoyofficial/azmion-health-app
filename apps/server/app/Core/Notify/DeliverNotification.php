<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Notify\Models\Notification;
use App\Core\People\Contracts\SwitchedOffPeople;
use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * Delivers one notification on one channel (spec/01 section 7 SendNotificationJob: 5 tries, backoff 10 s to 30 min,
 * `default` queue). Idempotent: it locks the row, exits when the channel is already in delivered_channels, and
 * records the outcome in the same transaction. A worker that dies after sending but before the commit can send once
 * more on retry; nothing else can.
 *
 * Encrypted on the queue: the rendered text may name a doctor or a medicine.
 */
final class DeliverNotification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 30, 120, 600, 1800];

    public function __construct(
        public readonly string $notificationId,
        public readonly string $createdAt,
        public readonly NotifyChannel $channel,
        public readonly ?RenderedMessage $message = null,
    ) {
        // Named, not left to the connection: the queue list of spec/01 section 7 is what Horizon supervises.
        $this->onQueue(QueueName::Default);
    }

    public function handle(ChannelRegistry $channels, Clock $clock, SwitchedOffPeople $people): void
    {
        DB::transaction(function () use ($channels, $clock, $people): void {
            $notification = Notification::query()->exactly($this->notificationId, $this->createdAt)->lockForUpdate()->first();

            // Gone (retention removed its month): there is nothing left to deliver.
            if ($notification === null) {
                return;
            }
            if (! in_array($this->channel, $notification->channels, true)) {
                throw new LogicException("notification {$notification->id} was not asked to go by {$this->channel->value}");
            }
            if (in_array($this->channel, $notification->delivered_channels, true)) {
                return;
            }

            $outcome = $this->isHeldBack($notification, $people)
                ? DeliveryOutcome::Skipped
                : $channels->for($this->channel)->deliver($notification, $this->channel, $this->message);

            $notification->delivered_channels = [...$notification->delivered_channels, $this->channel];
            if ($this->channel === NotifyChannel::Push) {
                $notification->push_status = $outcome->value;
            }
            $notification->updated_at = $clock->now();
            $this->saveExactly($notification);
        });
    }

    /**
     * Nothing goes out to a login that is switched off, and nothing about a switched-off person (CR-28, plan-WP-08 decision
     * 51), read now and not when the notice was written. Two exceptions: what guards the account (`security.`), because the
     * owner must hear it exactly now, and the account news of a child (`accounts.`) to the people who answer for it; not
     * those of an adult, who answers for themself (review RW8F0). The in-app row is
     * always kept and waits for the return; a channel held back is finished, so no later run sends it.
     */
    private function isHeldBack(Notification $notification, SwitchedOffPeople $people): bool
    {
        if ($this->channel === NotifyChannel::InApp || str_starts_with($notification->template_key, 'security.')) {
            return false;
        }
        if (DB::table('users')->where('id', $notification->user_id)->whereNotNull('closed_at')->exists()) {
            return true;
        }

        if ($notification->person_id === null || ! $people->isOff($notification->person_id)) {
            return false;
        }
        $ofChild = str_starts_with($notification->template_key, 'accounts.')
            && DB::table('persons')->where('id', $notification->person_id)->whereNotNull('user_id')->doesntExist();

        return ! $ofChild;
    }

    /** Retries used up: push shows it failed; the job itself lands in failed_jobs for the ops alert. */
    public function failed(?Throwable $exception): void
    {
        if ($this->channel !== NotifyChannel::Push) {
            return;
        }

        Notification::query()->exactly($this->notificationId, $this->createdAt)
            ->where('push_status', 'queued')
            ->update(['push_status' => 'failed', 'updated_at' => app(Clock::class)->now()->format(Notification::TIME_FORMAT)]);
    }

    /** Eloquent's save() would update by id alone and visit every partition; this names the row's own month. */
    private function saveExactly(Notification $notification): void
    {
        $changes = $notification->getDirty();
        Notification::query()->exactly($notification->id, $this->createdAt)->toBase()->update($changes);
    }
}
