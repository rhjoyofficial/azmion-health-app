<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Notify\Jobs\TellPlannedReminders;
use App\Core\Notify\Models\ScheduledNotification;
use App\Core\People\Contracts\SwitchedOffPeople;
use App\Core\Time\Clock;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * The reminders somebody planned (`scheduled_notifications`, plan-WP-15 decision 15): medicines, and "remind me again". Whoever
 * planned one answers for it through ReminderSources in the minute it is due. Each row is its own short transaction with the row
 * locked, so two clocks and a worker that dies tell it once: the row says `sent` in the same commit as the notice.
 */
final class PlannedReminders
{
    private const int READ_AT_ONCE = 500;

    private const int JOB_SIZE = 50;

    /** Nobody wants the reminder of yesterday morning after a long standstill. */
    private const int TOO_LATE_HOURS = 24;

    private const string MOMENT = 'Y-m-d H:i:s.uP';

    public function __construct(
        private readonly Clock $clock,
        private readonly ReminderSources $sources,
        private readonly Notifier $notifier,
        private readonly SwitchedOffPeople $switchedOff,
    ) {}

    /** Everything that is due, the longest waiting first. What is too late, or what nobody answers for, ends here. */
    public function handOut(): void
    {
        $now = $this->clock->now();
        ScheduledNotification::query()->where('status', 'pending')->where('fire_at', '<=', $now->subHours(self::TOO_LATE_HOURS)->format(self::MOMENT))
            ->toBase()->update(['status' => 'failed', 'updated_at' => $now->format(self::MOMENT)]);

        $unanswered = [];
        [$afterMoment, $afterId] = ['-infinity', '00000000-0000-0000-0000-000000000000'];
        do {
            $rows = DB::select("SELECT id, ref_type, fire_at FROM scheduled_notifications WHERE status = 'pending' AND fire_at <= ? AND fire_at >= ? AND (fire_at, id) > (?::timestamptz, ?::uuid) ORDER BY fire_at, id LIMIT ".self::READ_AT_ONCE,
                [$now->format(self::MOMENT), $afterMoment, $afterMoment, $afterId]);
            $ids = [];
            foreach ($rows as $row) {
                if ($this->sources->of($row->ref_type) === null) {
                    $unanswered[$row->ref_type][] = $row->id;
                } else {
                    $ids[] = $row->id;
                }
                [$afterMoment, $afterId] = [$row->fire_at, $row->id];
            }
            foreach (array_chunk($ids, self::JOB_SIZE) as $some) {
                TellPlannedReminders::dispatch($some);
            }
        } while (count($rows) === self::READ_AT_ONCE);

        foreach ($unanswered as $refType => $ids) {
            $ended = 0;
            foreach (array_chunk($ids, self::READ_AT_ONCE) as $some) {
                $ended += ScheduledNotification::query()->whereIn('id', $some)->where('status', 'pending')
                    ->toBase()->update(['status' => 'failed', 'updated_at' => $now->format(self::MOMENT)]);
            }
            report(new LogicException("{$ended} planned reminder(s) of the type {$refType} ended untold: nobody is bound in ReminderSources"));
        }
    }

    /** @param  list<string>  $ids */
    public function tell(array $ids): void
    {
        foreach ($ids as $id) {
            try {
                DB::transaction(fn () => $this->tellOne($id), 3);
            } catch (Throwable $fault) {
                report($fault);
                // A database that is down for a moment: the next minute tries again. Words that are missing stay missing.
                if (! $fault instanceof QueryException) {
                    $this->end($id, 'failed');
                }
            }
        }
    }

    private function tellOne(string $id): void
    {
        $now = $this->clock->now();
        // Another worker has it, or had it.
        $row = ScheduledNotification::query()->whereKey($id)->where('status', 'pending')->lock('for update skip locked')->first();
        $source = $row === null ? null : $this->sources->of($row->ref_type);
        if ($row === null || $source === null || $row->fire_at->greaterThan($now)) {
            return;
        }
        $user = User::query()->find($row->user_id);
        if (! $this->mayHear($user, $row->person_id) || ! $source->stillWanted($row->ref_id, $row->user_id)) {
            $this->end($id, 'cancelled');

            return;
        }
        $notice = $this->notifier->notify(
            $user, $row->template_key, $source->values($row->ref_id, $row->user_id), $source->link($row->ref_id, $row->user_id), $row->person_id,
            once: implode(':', [$row->template_key, $row->ref_type, $row->ref_id, $row->fire_at->format('U.u'), $row->user_id]),
            validUntil: $row->fire_at->addHours(self::TOO_LATE_HOURS),
            about: new MessageAbout($row->ref_type, $row->ref_id),
        );
        $this->end($id, 'sent', $notice?->id);
    }

    /** @phpstan-assert-if-true User $user */
    private function mayHear(?User $user, ?string $personId): bool
    {
        return $user !== null && in_array($user->status, ['active', 'locked'], true) && ($personId === null || ! $this->switchedOff->isOff($personId));
    }

    private function end(string $id, string $status, ?string $noticeId = null): void
    {
        ScheduledNotification::query()->whereKey($id)->where('status', 'pending')
            ->toBase()->update(['status' => $status, 'notification_id' => $noticeId, 'updated_at' => $this->clock->now()->format(self::MOMENT)]);
    }
}
