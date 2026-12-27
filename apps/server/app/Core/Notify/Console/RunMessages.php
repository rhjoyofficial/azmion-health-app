<?php

declare(strict_types=1);

namespace App\Core\Notify\Console;

use App\Core\Notify\FollowUps;
use App\Core\Notify\Jobs\LookAfterMessage;
use App\Core\Notify\MessageState;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Outbox;
use App\Core\Notify\Pot;
use App\Core\Notify\PotAlarm;
use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Every minute (plan-WP-15 decision 2): no message is forgotten. It sends nothing itself, it only hands out work: rows whose job
 * was lost, rows that waited for their time, and rows whose worker did not come back.
 */
#[Signature('messages:run {--finish : end every message that waits, before the program goes back to a version that does not know them}')]
#[Description('Hand out the SMS that wait, and look after those without an answer')]
final class RunMessages extends Command
{
    private const int BATCH = 500;

    /** So long the job of the Outbox may still be on its way; before that nobody else starts one. */
    private const int LOST_AFTER_SECONDS = 60;

    public function handle(Clock $clock, FollowUps $followUps, PotAlarm $alarm): int
    {
        $now = $clock->now();
        if ((bool) $this->option('finish')) {
            return $this->finish($now);
        }

        foreach ([...$this->due(MessageState::Queued, $now->subSeconds(self::LOST_AFTER_SECONDS)), ...$this->due(MessageState::Waiting, $now)] as $id => $pot) {
            Outbox::tell((string) $id, Pot::from($pot));
        }
        foreach ([...$this->due(MessageState::Sending, $now), ...$this->due(MessageState::Unknown, $now)] as $id => $_) {
            LookAfterMessage::dispatch((string) $id);
        }
        $followUps->run();
        rescue(fn () => $alarm->run());

        return self::SUCCESS;
    }

    /** @return array<string, string> id => pot, the longest waiting first */
    private function due(MessageState $state, CarbonImmutable $before): array
    {
        return MessageLog::query()->where('status', $state->value)
            ->where('due_at', '<=', $before->format('Y-m-d H:i:s.uP'))
            ->orderBy('due_at')->limit(self::BATCH)->pluck('pot', 'id')->all();
    }

    private function finish(CarbonImmutable $now): int
    {
        $ended = MessageLog::query()->whereIn('status', [MessageState::Queued->value, MessageState::Waiting->value])
            ->toBase()->update(['status' => MessageState::Skipped->value, 'reason' => 'finished', 'due_at' => null, 'to_enc' => null, 'updated_at' => $now->format('Y-m-d H:i:s.uP')]);
        $this->info("{$ended} message(s) ended without being sent.");

        return self::SUCCESS;
    }
}
