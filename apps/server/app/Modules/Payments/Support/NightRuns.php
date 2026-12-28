<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Payments\Enums\NightPart;
use App\Modules\Payments\Models\NightRun;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The places of a night (plan-WP-13 decision 42). One batch at a time has the night: it writes until when it is busy, and everything it
 * writes later counts only while that still stands in the row. So a batch that was taken for dead, and is not, changes nothing any more.
 */
final class NightRuns
{
    /** Dhaka. */
    public const string START = '01:30';

    /** Longer than a job may run. */
    private const int BUSY_SECONDS = 70;

    private const int STANDS_STILL_MINUTES = 10;

    /** A night that did not get done in a week is left: what was not compared comes in the newer ones. */
    private const int DAYS_MAX = 7;

    public function __construct(private readonly Clock $clock) {}

    /** The night of today, once it is time for it. */
    public function tonight(int $minutesLate = 0): ?string
    {
        $today = DhakaTime::date($this->clock->now());

        return $this->clock->now()->lessThan(DhakaTime::fromDhaka($today.' '.self::START)->addMinutes($minutesLate)) ? null : $today;
    }

    /** @param list<string> $parts of NightPart */
    public function begin(string $night, array $parts = NightPart::ASKING): void
    {
        $now = self::text($this->clock->now());
        DB::table('night_runs')->insertOrIgnore(array_map(static fn (string $part): array => ['night' => $night, 'part' => $part, 'started_at' => $now, 'moved_at' => $now, 'created_at' => $now, 'updated_at' => $now],
            $parts));
    }

    /**
     * The oldest one that is not done, if nobody is at it.
     *
     * @param  list<string>  $parts
     * @param  int  $busySeconds  longer than the job may run
     */
    public function take(array $parts = NightPart::ASKING, int $busySeconds = self::BUSY_SECONDS): ?NightRun
    {
        $run = $this->open($parts)->first();
        $now = $this->clock->now();
        $isMine = $run !== null && NightRun::query()->whereKey($run->id)->whereNull('finished_at')
            ->where(static fn (Builder $query) => $query->whereNull('busy_until')->orWhere('busy_until', '<=', self::text($now)))
            ->update(['busy_until' => self::text($now->addSeconds($busySeconds)), 'moved_at' => self::text($now)]) === 1;

        return $isMine ? $run->refresh() : null;
    }

    /**
     * Only by the batch that has the night. False: another one has it now.
     *
     * @param  array<string, mixed>  $values
     */
    public function write(NightRun $run, array $values): bool
    {
        $values['moved_at'] = $this->clock->now();
        $isMine = $run->busy_until !== null && NightRun::query()->whereKey($run->id)->where('busy_until', self::text($run->busy_until))
            ->update(array_map(static fn (mixed $value): mixed => $value instanceof CarbonInterface ? self::text($value) : $value, $values)) === 1;
        if ($isMine) {
            $run->forceFill($values)->syncOriginal();
        } else {
            Log::info('payments.night_is_taken', ['part' => $run->part]);
        }

        return $isMine;
    }

    public function isAnyOpen(): bool
    {
        return $this->open(NightPart::ASKING)->exists();
    }

    /**
     * Somebody has to start it: it stopped, or nobody was there at the hour.
     *
     * @param  list<string>  $parts
     */
    public function standsStill(array $parts = NightPart::ASKING, int $minutes = self::STANDS_STILL_MINUTES): bool
    {
        $first = $this->open($parts)->first();
        if ($first !== null) {
            return $first->moved_at->lessThanOrEqualTo($this->clock->now()->subMinutes($minutes));
        }
        $tonight = $this->tonight($minutes);

        return $tonight !== null && NightRun::query()->where('night', $tonight)->whereIn('part', $parts)->doesntExist();
    }

    /** What this night has used of its limit: the rows it asked about and those it had to leave. */
    public function used(NightRun $run): int
    {
        return (int) NightRun::query()->where('night', $run->night->toDateString())->whereIn('part', NightPart::LIMITED)->sum(DB::raw('asked + not_asked'));
    }

    /**
     * @param  list<string>  $parts
     * @return Builder<NightRun>
     */
    private function open(array $parts): Builder
    {
        return NightRun::query()->whereIn('part', $parts)->whereNull('finished_at')
            ->where('started_at', '>=', self::text($this->clock->now()->subDays(self::DAYS_MAX)))->orderBy('night')->orderByRaw('array_position(?::text[], part)', ['{'.implode(',', $parts).'}']);
    }

    /** With the parts of a second: the query builder drops them. */
    private static function text(CarbonInterface $time): string
    {
        return CarbonImmutable::instance($time)->utc()->format('Y-m-d H:i:s.uP');
    }
}
