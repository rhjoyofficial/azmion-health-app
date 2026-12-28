<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Core\Audit\AuditLogger;
use App\Core\Notify\MessageState;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Outbox;
use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Support\DeletionDates;
use App\Modules\Accounts\Support\DeletionNotices;
use App\Modules\Accounts\Support\Erasure\DeletionLocks;
use App\Modules\Accounts\Support\Erasure\DeletionStops;
use App\Modules\Accounts\Support\Erasure\FailedDeletion;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use LogicException;
use Throwable;

/**
 * The last notice before an erasure (plan-WP-08 decision 51), for one request. RunDueDeletionsJob queues it, one job a
 * request, 3 tries. Three steps, and no lock is held while a text goes out:
 *
 * 1. Under the locks: is it due, does nothing stand in the way, and who hears it. The time of THIS look is the time of the
 *    notice, so a number changed while the text was on its way makes the notice void.
 * 2. The texts, one receiver after the other. Each is a row that says what became of it, so a run after a crash finds the text
 *    that left and sends no second one (plan-WP-15 decision 1). When one of them fails the others are still asked; then nothing
 *    is recorded and the request stops, so that no parent gets the same text again with every try (review W8F2, M2). While one
 *    is still on its way nothing is decided: the run of the next hour looks again.
 * 3. Under the locks again: the notice and the later date are written, only when the request still waits for the same date. The
 *    time of the notice is that of the first text, taken from its row, and the full days are counted from the last one.
 */
final class SendDeletionNoticeJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Seconds the uniqueness lasts when a worker died with the job: shorter than the hour between two runs. */
    public int $uniqueFor = 3000;

    public function __construct(public readonly string $requestId)
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function uniqueId(): string
    {
        return $this->requestId;
    }

    public function handle(DeletionLocks $locks, DeletionStops $stops, DeletionNotices $notices, DeletionDates $dates, Outbox $outbox, AuditLogger $audit, Clock $clock): void
    {
        $checked = $locks->transaction(fn (): ?array => $this->check($locks, $stops, $notices, $dates, $clock));
        if ($checked === null) {
            return;
        }
        [$request, $receivers, $eraseAfter, $checkedAt] = $checked;

        [$given, $failed, $isOpen] = $this->tell($notices, $request, $receivers, $eraseAfter);
        if ($failed !== []) {
            $locks->transaction(function () use ($locks, $stops, $outbox, $request, $failed): void {
                $now = $this->stillTheSame($locks, $request);
                if ($now === null) {
                    return;
                }
                // Without a gateway nobody got a text: that is no fault of ours, and it is looked at like any other reason.
                array_values(array_unique($failed)) === ['no_service'] ? $stops->stop($now, DeletionStops::NO_TEXTS) : $stops->fail($now);
                $outbox->followedUp(array_keys($failed));
            });

            return;
        }
        if ($isOpen) {
            return;
        }

        $locks->transaction(function () use ($locks, $audit, $notices, $dates, $outbox, $request, $receivers, $given, $eraseAfter, $checkedAt): void {
            $now = $this->stillTheSame($locks, $request);
            if ($now === null || $request->erase_after === null) {
                return;
            }
            if ($given !== []) {
                $checkedAt = min($checkedAt, ...array_map(fn (MessageLog $row): CarbonImmutable => $row->claimed_at ?? $checkedAt, $given));
                $eraseAfter = max(array_map(fn (MessageLog $row): CarbonImmutable => $dates->afterNotice($request->erase_after, $row->sent_at ?? $checkedAt), $given));
            }
            $before = ['last_notice_at' => null, 'erase_after' => self::iso($request->erase_after)];
            $now->forceFill(['last_notice_at' => $checkedAt, 'last_notice_to' => array_map(fn (MessageLog $row): string => (string) $row->user_id, $given), 'erase_after' => $eraseAfter])->save();
            $audit->audit('deletion.last_notice_sent', $now, before: $before, after: ['last_notice_at' => self::iso($checkedAt), 'erase_after' => self::iso($eraseAfter)]);
            $notices->lastNoticeGiven($now, $receivers, $eraseAfter);
            $outbox->followedUp(array_map(fn (MessageLog $row): string => $row->id, $given));
        });
    }

    /**
     * Each receiver by itself, so that one who cannot be reached does not cost the others their notice. Nobody at all is right only
     * for a removed dependant: operations get that notice.
     *
     * @param  list<User>  $receivers
     * @return array{0: list<MessageLog>, 1: array<string, string>, 2: bool} the texts that were handed over; why the others were
     *                                                                       not, by the id of the row; whether one is still on its way
     */
    private function tell(DeletionNotices $notices, DataRightsRequest $request, array $receivers, CarbonImmutable $eraseAfter): array
    {
        [$given, $failed, $isOpen] = [[], [], false];
        foreach ($receivers as $user) {
            try {
                $row = $notices->textLastNotice($request, $user, $eraseAfter) ?? throw new LogicException('a receiver of the last notice has no number');
            } catch (Throwable $why) {
                report($why);
                $failed[$user->id] = 'fault';

                continue;
            }
            if (MessageState::from($row->status)->handedOver()) {
                $given[] = $row;
            } elseif ($row->due_at !== null) {
                $isOpen = true;
            } else {
                $failed[$row->id] = $row->reason ?? $row->status;
            }
        }

        return [$given, $failed, $isOpen];
    }

    /** @return array{0: DataRightsRequest, 1: list<User>, 2: CarbonImmutable, 3: CarbonImmutable}|null */
    private function check(DeletionLocks $locks, DeletionStops $stops, DeletionNotices $notices, DeletionDates $dates, Clock $clock): ?array
    {
        $request = $locks->take($this->requestId);
        $now = $clock->now();
        if ($request === null || $request->stopped_at !== null || $request->last_notice_at !== null || $request->erase_after === null
            || $dates->noticeFrom($request->erase_after)->greaterThan($now)) {
            return null;
        }
        $stop = $stops->atNotice($request);
        if ($stop !== null) {
            if ($stop->stoppedBy !== null) {
                $stops->stop($request, $stop->stoppedBy);
            }

            return null;
        }
        $receivers = $notices->receivers($request);
        // Only of a dependant the family removed may nobody be left: then operations get the notice.
        if ($receivers === [] && $request->person()->firstOrFail()->deleted_at === null) {
            $stops->stop($request, 'no_manager');

            return null;
        }

        return [$request, $receivers, $dates->afterNotice($request->erase_after, $now), $now];
    }

    /** The request under the locks, or null when somebody kept it, stopped it or told them already while the text went out. */
    private function stillTheSame(DeletionLocks $locks, DataRightsRequest $seen): ?DataRightsRequest
    {
        $request = $locks->take($this->requestId);

        return $request !== null && $request->stopped_at === null && $request->last_notice_at === null
            && $request->erase_after?->equalTo($seen->erase_after) === true ? $request : null;
    }

    private static function iso(?CarbonImmutable $at): ?string
    {
        return $at?->toIso8601ZuluString('microsecond');
    }

    /** The third try ended with an error: the request says so, and staff are told. The run of 10:00 tries it again. */
    public function failed(?Throwable $why): void
    {
        app(FailedDeletion::class)->mark($this->requestId);
    }
}
