<?php

declare(strict_types=1);

namespace App\Modules\Admin\Metrics;

use App\Core\Desk\CarefulRead;
use App\Core\Reports\Numbers;
use App\Core\Reports\Part;
use App\Core\Reports\Slice;
use App\Core\Reports\SmallCells;
use App\Core\Reports\Span;
use App\Core\Reports\Unit;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Admin\Reports\Question;
use App\Modules\Foundation\Support\PermissionSet;
use Illuminate\Contracts\Cache\Repository;

/**
 * The tiles somebody sees (plan-WP-24 decisions 4, 5 and 9). Who works with a thing sees its day: today from the tables, kept for a minute,
 * and yesterday as the night counted it. The medical lead sees no small number. The approver sees the last month that is over and the one
 * before, without small numbers, and no way to a list.
 */
final readonly class ReadTiles
{
    public const array NONE = ['span' => 'day', 'month' => null, 'tiles' => []];

    /** How long people waited, on the average: two numbers, so it is none by itself. */
    private const string WAIT = 'wait_average';

    private const int KEEP_SECONDS = 60;

    /** Tile => the roles that see it whole, those that see no small number, and those that see only months. */
    private const array TILES = [
        'consults_done' => [['OPS', 'ADM'], ['ML'], ['APR']],
        'bookings_coming' => [['OPS', 'ADM'], [], []],
        self::WAIT => [['OPS', 'ADM'], ['ML'], []],
        'no_shows' => [['OPS', 'ADM'], [], []],
        'bookings_cancelled' => [['OPS', 'ADM'], [], []],
        'complaints_came' => [['OPS', 'ADM'], ['ML'], ['APR']],
        'money_paid' => self::MONEY,
        'money_back' => self::MONEY,
        'money_doctors' => self::MONEY,
        'money_partners' => self::MONEY,
        'money_ours' => self::MONEY,
    ];

    private const array MONEY = [['FIN', 'ADM'], [], ['APR']];

    /** Tile => the report with the same number. Not the complaints: that report leaves out what the own list leaves out. */
    private const array REPORTS = [
        'consults_done' => 'consults', self::WAIT => 'consults', 'no_shows' => 'consults', 'bookings_cancelled' => 'consults',
        'money_paid' => 'money', 'money_back' => 'money', 'money_doctors' => 'money', 'money_partners' => 'money', 'money_ours' => 'money',
    ];

    /** What the sums of a month are divided by in their report. */
    private const array GROUPS = ['consults_done' => Part::Field, 'complaints_came' => Part::Topic];

    public function __construct(
        private PermissionSet $permissions,
        private Numbers $numbers,
        private DailyMetrics $past,
        private SettingsService $settings,
        private Repository $cache,
        private Clock $clock,
    ) {}

    public function isAdmin(User $staff): bool
    {
        return in_array('ADM', $this->permissions->rolesFor($staff), true);
    }

    /** @return array{span: string, month: string|null, tiles: list<array<string, mixed>>} */
    public function for(User $staff): array
    {
        $roles = $this->permissions->rolesFor($staff);
        $holds = static fn (array $some): bool => array_intersect($some, $roles) !== [];
        $days = array_filter(self::TILES, static fn (array $who): bool => $holds([...$who[0], ...$who[1]]));

        return $days === []
            ? $this->months(array_keys(array_filter(self::TILES, static fn (array $who): bool => $holds($who[2]))))
            : $this->days($staff, array_map(static fn (array $who): bool => $holds($who[0]), $days));
    }

    /**
     * @param  array<string, bool>  $tiles  tile => is it seen whole
     * @return array{span: string, month: string|null, tiles: list<array<string, mixed>>}
     */
    private function days(User $staff, array $tiles): array
    {
        $today = DhakaTime::date($this->clock->now());
        $now = $this->values(array_keys($tiles), Span::day($today));
        $before = $this->past->of(DhakaTime::date($this->clock->now()->subDay()));

        $rows = [];
        foreach ($tiles as $key => $isWhole) {
            $rows[] = $this->tile($key, $now, $before, $isWhole, match (true) {
                $key === 'bookings_coming' && $staff->can('booking.bookings.read_office') => "/admin/bookings?filter[day]={$today}&filter[status]=confirmed",
                $isWhole && isset(self::REPORTS[$key]) && $staff->can(Question::RIGHT) => '/admin/reports/'.self::REPORTS[$key]."?from={$today}&to={$today}",
                default => null,
            });
        }

        return ['span' => 'day', 'month' => null, 'tiles' => $rows];
    }

    /**
     * @param  list<string>  $tiles
     * @return array{span: string, month: string|null, tiles: list<array<string, mixed>>}
     */
    private function months(array $tiles): array
    {
        if ($tiles === []) {
            return self::NONE;
        }
        $first = DhakaTime::toDhaka($this->clock->now())->startOfMonth();
        $month = static fn (int $back): Span => Span::days(DhakaTime::date($first->subMonths($back)), DhakaTime::date($first->subMonths($back - 1)->subDay()));
        [$last, $before] = [$this->asReported($this->values($tiles, $month(1)), $month(1)), $this->asReported($this->values($tiles, $month(2)), $month(2))];

        return ['span' => 'month', 'month' => substr($month(1)->from, 0, 7),
            'tiles' => array_map(fn (string $key): array => $this->tile($key, $last, array_filter($before, is_int(...)), false, null), $tiles)];
    }

    /**
     * A count whose report hides its sum counts as one here, so that it is hidden with everything that belongs to it.
     *
     * @param  array<string, int|null>  $values
     * @return array<string, int|null>
     */
    private function asReported(array $values, Span $month): array
    {
        foreach (array_intersect_key(self::GROUPS, array_filter($values)) as $key => $part) {
            $counts = array_map(static fn (Slice $one): int => $one->value, $this->numbers->get($key)->of($month, [$part]));
            $values[$key] = SmallCells::in($counts, $this->settings->int('reports.min_cell_size'))->total ? 1 : $values[$key];
        }

        return $values;
    }

    /**
     * @param  array<string, int|null>  $now  number => value; null: it could not be read
     * @param  array<string, int>  $before
     * @return array<string, mixed> of StaffTile
     */
    private function tile(string $key, array $now, array $before, bool $isWhole, ?string $url): array
    {
        $needs = $key === self::WAIT ? ['consults_done', 'wait_seconds'] : [$key];
        $isRead = array_filter($needs, static fn (string $one): bool => ! isset($now[$one])) === [];
        $isSmall = $isRead && ! $isWhole && $this->isSmall($key, $now);
        $value = $isRead && ! $isSmall ? self::value($key, $now) : null;

        return [
            'key' => $key,
            'unit' => ($key === self::WAIT ? Unit::Seconds : $this->numbers->get($key)->unit())->value,
            'state' => match (true) {
                ! $isRead => 'unread',
                $isSmall => 'small',
                default => $value === null ? 'empty' : 'shown',
            },
            'value' => $value,
            'before' => $isWhole || ! $this->isSmall($key, $before) ? self::value($key, $before) : null,
            'url' => $url,
        ];
    }

    /**
     * The number itself, or the consults its money and its time belong to. Money of a month in which no consult ended belongs to consults
     * that nobody counts here, so it counts as few.
     *
     * @param  array<string, int|null>  $values
     */
    private function isSmall(string $key, array $values): bool
    {
        $counted = $values[$key === 'complaints_came' ? $key : 'consults_done'] ?? 0;

        return SmallCells::in(['all' => $counted], $this->settings->int('reports.min_cell_size'))->total
            || ($counted === 0 && str_starts_with($key, 'money_') && ($values[$key] ?? 0) !== 0);
    }

    /** @param  array<string, int|null>  $values */
    private static function value(string $key, array $values): ?int
    {
        if ($key !== self::WAIT) {
            return $values[$key] ?? null;
        }
        $consults = $values['consults_done'] ?? 0;

        return $consults === 0 || ! isset($values['wait_seconds']) ? null : intdiv($values['wait_seconds'], $consults);
    }

    /**
     * @param  list<string>  $tiles
     * @return array<string, int|null>
     */
    private function values(array $tiles, Span $span): array
    {
        $keys = array_values(array_unique(array_merge(...array_map(static fn (string $key): array => match (true) {
            $key === self::WAIT => ['consults_done', 'wait_seconds'],
            str_starts_with($key, 'money_') => ['consults_done', $key],
            default => [$key],
        }, $tiles))));

        return array_combine($keys, array_map(function (string $key) use ($span): ?int {
            $name = "staff_home.number.{$key}.{$span->from}.{$span->to}";
            $kept = $this->cache->get($name);
            if (is_int($kept)) {
                return $kept;
            }
            [$isRead, $value] = CarefulRead::of(fn (): int => $this->numbers->get($key)->of($span)[0]->value);
            if ($isRead) {
                $this->cache->put($name, $value, self::KEEP_SECONDS);
            }

            return $value;
        }, $keys));
    }
}
