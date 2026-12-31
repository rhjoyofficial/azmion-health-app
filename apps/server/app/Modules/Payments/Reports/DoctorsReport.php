<?php

declare(strict_types=1);

namespace App\Modules\Payments\Reports;

use App\Core\Reports\Ask;
use App\Core\Reports\Column;
use App\Core\Reports\HiddenCells;
use App\Core\Reports\HidesSmall;
use App\Core\Reports\MonthTable;
use App\Core\Reports\Names;
use App\Core\Reports\Numbers;
use App\Core\Reports\Part;
use App\Core\Reports\Report;
use App\Core\Reports\Sight;
use App\Core\Reports\Span;
use App\Core\Reports\Unit;
use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Support\PermissionSet;
use App\Modules\Payments\Contracts\MoneyFigures;

/**
 * Each doctor over a time (plan-WP-24 decision 6): consults, waiting, who did not come, stars when they are switched on, their part and what
 * the bank paid. There are two of it: the medical lead gets the one without money.
 */
final readonly class DoctorsReport implements Report
{
    /** Column => the number it adds up, and the part of it. */
    private const array COUNTS = ['done' => ['consults_done', []], 'patient_absent' => ['no_shows', ['by' => 'patient']], 'doctor_absent' => ['no_shows', ['by' => 'doctor']]];

    private const array MONEY = ['share' => 'partTaka', 'paid_out' => 'paidOutTaka'];

    public function __construct(
        private PermissionSet $permissions,
        private Numbers $numbers,
        private MoneyFigures $books,
        private HidesSmall $small,
        private SettingsService $settings,
        private bool $withMoney,
    ) {}

    public function key(): string
    {
        return $this->withMoney ? 'doctors' : 'doctors_work';
    }

    public function sight(User $user): ?Sight
    {
        return Sight::of($this->permissions->rolesFor($user), $this->withMoney ? ['FIN', 'ADM'] : [], [$this->withMoney ? 'APR' : 'ML']);
    }

    public function narrows(Sight $sight): array
    {
        return [];
    }

    public function columns(Sight $sight): array
    {
        return [
            new Column('doctor'), new Column('field'),
            ...array_map(static fn (string $key): Column => new Column($key, Unit::Count, adds: true), array_keys(self::COUNTS)),
            new Column('wait_average', Unit::Seconds),
            ...($this->hasStars() ? [new Column('stars')] : []),
            ...($this->withMoney ? array_map(static fn (string $key): Column => new Column($key, Unit::Taka, adds: true), array_keys(self::MONEY)) : []),
        ];
    }

    public function rows(Ask $ask): iterable
    {
        $counts = array_map(fn (array $number): array => $this->read($ask->span, ...$number), self::COUNTS);
        [$waits, $reviews, $stars] = [$this->read($ask->span, 'wait_seconds'), $this->read($ask->span, 'reviews_with_stars'), $this->read($ask->span, 'stars_given')];
        $money = $this->withMoney ? $this->books->ofDoctors($ask->span) : [];
        $hidden = $ask->sight === Sight::Sums ? $this->hidden($ask->span) : [];
        $isHidden = static fn (string $column, string $doctor): bool => ($hidden[$column] ?? null)?->hides($doctor) === true;

        [$names, $fields, $fieldOf] = [Names::doctors(), Names::fields(), Names::fieldOfDoctors()];
        $doctors = array_map(strval(...), array_keys([...array_merge(...array_map(self::sum(...), array_values($counts))), ...self::sum($reviews), ...$money]));
        sort($doctors, SORT_STRING);
        foreach ($doctors as $doctor) {
            $row = ['doctor' => $names[$doctor] ?? Words::get($doctor === '' ? 'reports.none' : 'reports.doctor_gone'), 'field' => $fields[$fieldOf[$doctor] ?? ''] ?? null];
            $sums = array_map(static fn (array $months): int => self::sum($months)[$doctor] ?? 0, $counts);
            foreach ($sums as $key => $count) {
                $row += $isHidden($key, $doctor) ? [] : [$key => $count];
            }
            if (! $isHidden('done', $doctor)) {
                $row['wait_average'] = $sums['done'] === 0 ? null : intdiv(self::sum($waits)[$doctor] ?? 0, $sums['done']);
            }
            if ($this->hasStars() && ! $isHidden('stars', $doctor)) {
                $row['stars'] = self::average(self::sum($stars)[$doctor] ?? 0, self::sum($reviews)[$doctor] ?? 0);
            }
            foreach ($this->withMoney && ! $isHidden('money', $doctor) ? self::MONEY : [] as $key => $sum) {
                $row[$key] = $money[$doctor][$sum] ?? 0;
            }
            yield $row;
        }
    }

    public function sums(Ask $ask): array
    {
        $all = $this->withMoney ? $this->books->of($ask->span) : null;
        $sums = [
            ...array_map(fn (array $number): int => $this->numbers->get($number[0])->of($ask->span, [], $number[1])[0]->value, self::COUNTS),
            ...($all === null ? [] : ['share' => $all->doctorsTaka, 'paid_out' => $all->paidOutTaka]),
        ];
        if ($ask->sight === Sight::Rows) {
            return $sums;
        }
        $hidden = $this->hidden($ask->span);

        return array_filter($sums, static fn (string $key): bool => ! $hidden[isset(self::MONEY[$key]) ? 'money' : $key]->total, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Each count is a table of its own. A doctor stands under a speciality whose sum the report of the consults shows.
     *
     * @return array<string, HiddenCells> column => what is not shown
     */
    private function hidden(Span $span): array
    {
        $fieldOf = Names::fieldOfDoctors();
        $counts = array_map(fn (array $number): array => $this->read($span, ...$number), self::COUNTS);
        $hasMoney = [];
        if ($this->withMoney) {
            foreach ($span->months() as $month) {
                $days = Span::month($month);
                $hasMoney[$month] = array_map(static fn (array $sums): bool => $sums['partTaka'] !== 0 || $sums['paidOutTaka'] !== 0, $this->books->ofDoctors($days));
            }
        }
        $reviews = self::sum($this->read($span, 'reviews_with_stars'));
        $done = $this->small->overMonths($counts['done'], $hasMoney, $fieldOf);

        return [
            ...array_map(fn (array $table): HiddenCells => $this->small->overMonths($table, under: $fieldOf), $counts),
            'done' => $done,
            'money' => $done,
            // An average of few says what one of them gave.
            'stars' => new HiddenCells([...$done->groups, ...array_map(strval(...), array_keys(array_filter($reviews, fn (int $count): bool => $count < $this->small->min())))], false),
        ];
    }

    private function hasStars(): bool
    {
        return $this->settings->bool('reviews.ratings_enabled');
    }

    /**
     * @param  array<string, string>  $only
     * @return array<string, array<string, int>> month => doctor => value
     */
    private function read(Span $span, string $number, array $only = []): array
    {
        return MonthTable::of($this->numbers->get($number)->of($span, [Part::Month, Part::Doctor], $only), Part::Doctor);
    }

    /**
     * @param  array<string, array<string, int>>  $months
     * @return array<string, int> doctor => value of all months
     */
    private static function sum(array $months): array
    {
        $sums = [];
        foreach ($months as $doctors) {
            foreach ($doctors as $doctor => $value) {
                $sums[$doctor] = $value + ($sums[$doctor] ?? 0);
            }
        }

        return $sums;
    }

    /** One decimal, in whole numbers only: 4.25 is 4.3 on every machine, as everywhere we show stars. */
    private static function average(int $stars, int $reviews): ?string
    {
        if ($reviews === 0) {
            return null;
        }
        $tenths = intdiv($stars * 20 + $reviews, $reviews * 2);

        return intdiv($tenths, 10).'.'.($tenths % 10);
    }
}
