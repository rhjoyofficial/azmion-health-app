<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Core\Audit\AuditLogger;
use App\Core\Notify\Sms\SmsUnavailable;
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
use Throwable;

/**
 * The last notice before an erasure (plan-WP-08 decision 51), for one request. RunDueDeletionsJob queues it, one job a
 * request, 3 tries. Three steps, and no lock is held while a text goes out:
 *
 * 1. Under the locks: is it due, does nothing stand in the way, and who hears it. The time of THIS look is the time of the
 *    notice, so a number changed while the text was on its way makes the notice void.
 * 2. The texts, one receiver after the other. Sent first and recorded after: a crash between the two sends a text twice,
 *    never not at all. When one of them fails the others are still asked, once; then nothing is recorded and the request
 *    stops, so that no parent gets the same text again with every try (review W8F2, M2).
 * 3. Under the locks again: the notice and the later date are written, only when the request still waits for the same date.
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

    public function handle(DeletionLocks $locks, DeletionStops $stops, DeletionNotices $notices, DeletionDates $dates, AuditLogger $audit, Clock $clock): void
    {
        $checked = $locks->transaction(fn (): ?array => $this->check($locks, $stops, $notices, $dates, $clock));
        if ($checked === null) {
            return;
        }
        [$request, $receivers, $eraseAfter, $checkedAt] = $checked;

        [$given, $failed] = $this->tell($notices, $request, $receivers, $eraseAfter);
        if ($failed !== []) {
            $locks->transaction(function () use ($locks, $stops, $request, $failed): void {
                $now = $this->stillTheSame($locks, $request);
                if ($now === null) {
                    return;
                }
                // Without a gateway nobody got a text: that is no fault of ours, and it is looked at like any other reason.
                if (array_filter($failed, fn (Throwable $why): bool => ! $why instanceof SmsUnavailable) === []) {
                    $stops->stop($now, DeletionStops::NO_TEXTS);
                } else {
                    $stops->fail($now);
                }
            });

            return;
        }

        $locks->transaction(function () use ($locks, $audit, $request, $given, $eraseAfter, $checkedAt): void {
            $now = $this->stillTheSame($locks, $request);
            if ($now === null) {
                return;
            }
            $before = ['last_notice_at' => null, 'erase_after' => self::iso($request->erase_after)];
            $now->forceFill(['last_notice_at' => $checkedAt, 'last_notice_to' => $given, 'erase_after' => $eraseAfter])->save();
            $audit->audit('deletion.last_notice_sent', $now, before: $before, after: ['last_notice_at' => self::iso($checkedAt), 'erase_after' => self::iso($eraseAfter)]);
        });
    }

    /**
     * Each receiver by a call of its own, so that one who cannot be reached does not cost the others their notice. An empty
     * list is one call: the notice of a removed dependant with nobody left goes to operations.
     *
     * @param  list<User>  $receivers
     * @return array{0: list<string>, 1: list<Throwable>} who was handed the notice, and what went wrong
     */
    private function tell(DeletionNotices $notices, DataRightsRequest $request, array $receivers, CarbonImmutable $eraseAfter): array
    {
        [$given, $failed] = [[], []];
        foreach ($receivers === [] ? [[]] : array_map(fn (User $one): array => [$one], $receivers) as $to) {
            try {
                array_push($given, ...$notices->lastNotice($request, $to, $eraseAfter));
            } catch (Throwable $why) {
                if (! $why instanceof SmsUnavailable) {
                    report($why);
                }
                $failed[] = $why;
            }
        }

        return [$given, $failed];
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
