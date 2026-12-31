<?php

declare(strict_types=1);

namespace App\Core\Desk;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as Records;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Makes a line of the desk from the rows that wait: one question, and an end at a thousand. */
final readonly class DeskCount
{
    private const int MOST = 1000;

    public function __construct(private SettingsService $settings, private Clock $clock) {}

    /**
     * Things without a date of their own: late after so many hours, from `desk.late_hours` when the module has no number for it.
     *
     * @param  Builder|Records<covariant Model>  $rows
     * @param  literal-string  $column  since when one waits
     */
    public function since(Builder|Records $rows, string $column, ?string $url, ?int $lateHours = null): ?DeskLine
    {
        return $this->line($rows, $column, $url, false, $this->clock->now()->subHours($lateHours ?? $this->settings->int('desk.late_hours')));
    }

    /**
     * @param  Builder|Records<covariant Model>  $rows
     * @param  literal-string  $column  the date it must be done by
     */
    public function due(Builder|Records $rows, string $column, ?string $url): ?DeskLine
    {
        return $this->line($rows, $column, $url, true, $this->clock->now());
    }

    /**
     * @param  Builder|Records<covariant Model>  $rows
     * @param  literal-string  $column
     */
    private function line(Builder|Records $rows, string $column, ?string $url, bool $isDue, CarbonImmutable $lateBefore): ?DeskLine
    {
        $oldest = ($rows instanceof Records ? $rows->toBase() : $rows)->clone()->reorder($column)->select([DB::raw("{$column} AS moment")])->limit(self::MOST + 1);
        /** @var object{many: int, oldest: string|null, late: int} $found */
        $found = DB::query()->fromSub($oldest, 'waiting')
            ->selectRaw('count(*) AS many, min(moment) AS oldest, count(*) FILTER (WHERE moment < ?) AS late', [$lateBefore->format('Y-m-d H:i:s.uP')])->first();

        return $found->oldest === null ? null : new DeskLine(min((int) $found->many, self::MOST), $found->many > self::MOST,
            CarbonImmutable::parse($found->oldest)->utc(), $isDue, min((int) $found->late, self::MOST), $url);
    }
}
