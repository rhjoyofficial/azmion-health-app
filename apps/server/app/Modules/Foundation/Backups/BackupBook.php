<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Backups;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Foundation\Models\BackupRun;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * What was copied, when, and what a restore proved (plan-WP-25 decisions 1, 2 and 6). The programs beside the app hold the key and do the
 * work; they ask here which copy it is tonight and say here how it ended. A copy never says of itself that it can be read: the restore does.
 */
final readonly class BackupBook
{
    public const string FULL = 'db_full';

    public const string DIFFERENCE = 'db_diff';

    public const string FILES = 'files_copy';

    public const string DRILL = 'restore_drill';

    public const string REPLAY = 'restore_replay';

    /** Longer than any of them takes: whoever is still "running" then has died. */
    private const int DEAD_AFTER_HOURS = 12;

    /** The copy of the files says at every file that it still moves (stillGoing). Longer than one file takes, shorter than the hour to its next turn. */
    private const int FILES_STILL_MINUTES = 45;

    /** A good one of this age is asked for again, whatever the day of the week. Six and a half: the night does not start to the minute. */
    private const int WEEK_HOURS = 156;

    public function __construct(private SettingsService $settings, private Clock $clock, private MomentOfTheSource $source) {}

    /** The kind of tonight's copy: a full one on its day, and whenever there is none of this week. */
    public function beginDatabase(): BackupRun
    {
        $isFull = $this->isDay($this->settings->int('backup.full_weekday')) || ! $this->isGood(self::FULL);

        return $this->begin($isFull ? self::FULL : self::DIFFERENCE, 'database');
    }

    /** @throws BackupRefused one of this kind is going on */
    public function begin(string $kind, string $target): BackupRun
    {
        $now = $this->clock->now();
        $dead = $kind === self::FILES ? ['updated_at', $now->subMinutes(self::FILES_STILL_MINUTES)] : ['started_at', $now->subHours(self::DEAD_AFTER_HOURS)];
        BackupRun::query()->where('kind', $kind)->where('status', 'running')->where($dead[0], '<', $dead[1])
            ->update(['status' => 'failed', 'finished_at' => $now, 'error' => 'never_finished', 'updated_at' => $now]);
        try {
            return DB::transaction(static fn (): BackupRun => BackupRun::query()->create(['kind' => $kind, 'target' => $target, 'status' => 'running', 'started_at' => $now, 'updated_at' => $now]));
        } catch (UniqueConstraintViolationException) {
            throw new BackupRefused("a run of {$kind} is still going");
        }
    }

    /** @throws BackupRefused it was taken for broken meanwhile, and another one may be at work */
    public function stillGoing(string $id): void
    {
        if (BackupRun::query()->whereKey($id)->where('status', 'running')->update(['updated_at' => $this->clock->now()]) === 0) {
            throw new BackupRefused('this run was taken for broken');
        }
    }

    /**
     * The restore of this week, with what must stand there afterwards; null when it is not its turn.
     *
     * @return array{run: BackupRun, copy: BackupRun, files_until: string|null}|null
     *
     * @throws BackupRefused there is no copy to restore, which is written down as a failed restore
     */
    public function beginDrill(): ?array
    {
        if (! $this->isDay($this->settings->int('backup.drill_weekday')) && $this->isGood(self::DRILL)) {
            return null;
        }
        $copy = BackupRun::query()->whereIn('kind', [self::FULL, self::DIFFERENCE])->where('status', 'ok')->orderByDesc('started_at')->first();
        $run = $this->begin(self::DRILL, $copy->label ?? 'none');
        if ($copy === null) {
            $this->fail($run->id, 'no_copy');

            throw new BackupRefused('there is no copy to restore');
        }

        return ['run' => $run, 'copy' => $copy, 'files_until' => $this->lastGood(self::FILES)?->started_at->utc()->format('Y-m-d\TH:i:s.u\Z')];
    }

    /** The copy of the database is there. Only now is it counted what stood in the tables: the running log carries a restore up to here. */
    public function databaseIsCopied(string $id, string $label, int $bytes): void
    {
        $this->running($id, [self::FULL, self::DIFFERENCE]);
        $moment = $this->source->take();
        $this->end($id, ['status' => 'ok', 'label' => $label, 'size_bytes' => $bytes, 'row_counts' => $moment, 'data_until' => $this->clock->now()]);
    }

    /** @param  array{copied: int, removed: int, missing: int}  $counts */
    public function filesAreCopied(string $id, array $counts, CarbonImmutable $until): void
    {
        $this->end($id, ['row_counts' => $counts, 'data_until' => $until] + ($counts['missing'] === 0 ? ['status' => 'ok'] : ['status' => 'failed', 'error' => 'files_missing']));
    }

    /** @param  array<string, mixed>  $proof  what RestoreCheck found */
    public function restoreIsChecked(string $id, array $proof): void
    {
        $this->running($id, [self::DRILL]);
        $this->end($id, ['proof' => $proof] + (($proof['problems'] ?? null) === [] ? ['status' => 'ok'] : ['status' => 'failed', 'error' => 'drill_found_problems']));
    }

    /** @param  array<string, mixed>  $proof  what Replay did and what is left */
    public function replayIsDone(string $id, array $proof, bool $opens): void
    {
        $this->end($id, ['proof' => $proof] + ($opens ? ['status' => 'ok'] : ['status' => 'failed', 'error' => 'still_shut']));
    }

    /** @param  string  $code  one short word of ours: what a program printed may hold names of machines, or worse */
    public function fail(string $id, string $code): void
    {
        if (preg_match('/\A[a-z][a-z_]{2,40}\z/', $code) !== 1) {
            throw new BackupRefused('a failure is one short word like no_room');
        }
        $this->end($id, ['status' => 'failed', 'error' => $code]);
    }

    public function lastGood(string $kind): ?BackupRun
    {
        return BackupRun::query()->where('kind', $kind)->where('status', 'ok')->orderByDesc('started_at')->first();
    }

    /**
     * What the program that makes the copies is told: it throws a full copy away when the next one is so many days old, because it keeps the
     * youngest copy beyond the days as well. With a full copy a week the oldest is then never older than keepDays().
     */
    public function expireFullAfterDays(): int
    {
        return $this->keepDays() - 8;
    }

    public function keepDays(): int
    {
        return $this->settings->int('retention.backups.days');
    }

    /** @param  array<string, mixed>  $with */
    private function end(string $id, array $with): void
    {
        DB::transaction(function () use ($id, $with): void {
            $this->running($id)->forceFill([...$with, 'finished_at' => $this->clock->now()])->save();
        });
    }

    /** @param  list<string>|null  $kinds */
    private function running(string $id, ?array $kinds = null): BackupRun
    {
        $run = BackupRun::query()->whereKey($id)->when($kinds !== null, fn ($query) => $query->whereIn('kind', $kinds ?? []))->lockForUpdate()->first();

        return $run !== null && $run->status === 'running' ? $run : throw new BackupRefused('there is no such run going on');
    }

    private function isGood(string $kind): bool
    {
        return $this->lastGood($kind)?->started_at->greaterThan($this->clock->now()->subHours(self::WEEK_HOURS)) ?? false;
    }

    private function isDay(int $weekday): bool
    {
        return $this->clock->now()->setTimezone('Asia/Dhaka')->dayOfWeekIso === $weekday;
    }
}
