<?php

declare(strict_types=1);

namespace App\Modules\Calls\Reports;

use App\Core\Reports\Ask;
use App\Core\Reports\Column;
use App\Core\Reports\HidesSmall;
use App\Core\Reports\MonthTable;
use App\Core\Reports\Names;
use App\Core\Reports\Numbers;
use App\Core\Reports\Part;
use App\Core\Reports\Report;
use App\Core\Reports\RowPieces;
use App\Core\Reports\Sight;
use App\Core\Reports\Unit;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Booking\Numbers\AlertCallsNotHeld;
use App\Modules\Booking\Numbers\BookingsCancelled;
use App\Modules\Calls\Numbers\ConsultNumber;
use App\Modules\Foundation\Support\PermissionSet;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The consults of a time (plan-WP-24 decision 6): done, nobody came, cancelled, or a call after an alert that was not held, each on its own
 * day. A row for each by the number of its booking, or for whoever sees sums only a row for each month and speciality.
 */
final readonly class ConsultsReport implements Report
{
    private const array ROWS = ['OPS', 'ADM'];

    private const array SUMS = ['ML', 'APR'];

    /** Column => the number it adds up, and the part of it. */
    private const array COUNTS = [
        'done' => ['consults_done', []],
        'patient_absent' => ['no_shows', ['by' => 'patient']],
        'doctor_absent' => ['no_shows', ['by' => 'doctor']],
        'cancelled' => ['bookings_cancelled', []],
        'alert_not_held' => ['alert_calls_not_held', []],
    ];

    private const array MODES = ['video', 'audio'];

    private const array KINDS = ['scheduled', 'instant', 'follow_up', 'report_followup', 'referral', 'alert_followup'];

    private const array TIMES = ['wait' => 'wait_seconds', 'length' => 'call_seconds'];

    public function __construct(private PermissionSet $permissions, private Numbers $numbers, private HidesSmall $small) {}

    public function key(): string
    {
        return 'consults';
    }

    public function sight(User $user): ?Sight
    {
        return Sight::of($this->permissions->rolesFor($user), self::ROWS, self::SUMS);
    }

    public function narrows(Sight $sight): array
    {
        $field = [Part::Field->value => Names::fields()];
        $words = static fn (string $of, array $values): array => array_combine($values, array_map(static fn (string $value): string => Words::get("booking.{$of}.{$value}"), $values));

        // For the sums the speciality only: the same table once for all and once for video would tell what audio was hidden for.
        return $sight === Sight::Sums ? $field
            : [...$field, Part::Mode->value => $words('mode', self::MODES), Part::Kind->value => $words('kind', self::KINDS)];
    }

    public function columns(Sight $sight): array
    {
        $counts = array_map(static fn (string $key): Column => new Column($key, Unit::Count, adds: true), array_keys(self::COUNTS));

        return $sight === Sight::Sums
            ? [new Column('month', Unit::Month), new Column('field'), ...$counts, new Column('wait_average', Unit::Seconds), new Column('length_average', Unit::Seconds)]
            : [new Column('day', Unit::Day), new Column('booking'), new Column('field'), new Column('doctor'), new Column('mode'), new Column('kind'), new Column('outcome'),
                ...$counts, new Column('wait', Unit::Seconds, adds: true), new Column('length', Unit::Seconds, adds: true)];
    }

    public function rows(Ask $ask): iterable
    {
        if ($ask->sight === Sight::Sums) {
            yield from $this->table($ask)->rows();

            return;
        }
        [$fields, $doctors] = [Names::fields(), Names::doctors()];
        foreach (RowPieces::of($this->all($ask)) as $row) {
            /** @var object{day: string, number: string, speciality_id: string, doctor_id: string, mode: string, kind: string, outcome: string, by_side: string|null, wait_s: int|null, length_s: int|null} $row */
            $is = static fn (string $outcome): int => $row->outcome === $outcome ? 1 : 0;
            yield [
                'day' => $row->day, 'booking' => $row->number, 'field' => $fields[$row->speciality_id] ?? null, 'doctor' => $doctors[$row->doctor_id] ?? null,
                'mode' => Words::get("booking.mode.{$row->mode}"), 'kind' => Words::get("booking.kind.{$row->kind}"),
                'outcome' => Words::get("reports.outcome.{$row->outcome}".($row->by_side === null ? '' : "_by_{$row->by_side}")),
                'done' => $is('done'), 'patient_absent' => $is('patient_absent'), 'doctor_absent' => $is('doctor_absent'), 'cancelled' => $is('cancelled'), 'alert_not_held' => $is('alert_not_held'),
                'wait' => $row->wait_s === null ? null : (int) $row->wait_s, 'length' => $row->length_s === null ? null : (int) $row->length_s,
            ];
        }
    }

    public function sums(Ask $ask): array
    {
        if ($ask->sight === Sight::Sums) {
            return $this->table($ask)->sums(array_keys(self::COUNTS));
        }
        $of = fn (string $number, array $only = []): int => $this->numbers->get($number)->of($ask->span, [], [...$ask->only, ...$only])[0]->value;

        return [...array_map(static fn (array $number): int => $of(...$number), self::COUNTS), ...array_map(static fn (string $number): int => $of($number), self::TIMES)];
    }

    private function table(Ask $ask): MonthTable
    {
        $read = fn (string $number, array $only = []): array => MonthTable::of($this->numbers->get($number)->of($ask->span, [Part::Month, Part::Field], $only), Part::Field);
        $table = new MonthTable('field', [...Names::fields(), '' => Words::get('reports.none')], $ask->only['field'] ?? null);

        $done = [];
        foreach (self::COUNTS as $key => $number) {
            $cells = $read(...$number);
            $table->column($key, $cells, $this->small->inEachMonth($cells));
            $done = $key === 'done' ? $cells : $done;
        }
        foreach (self::TIMES as $key => $number) {
            $table->column("{$key}_average", self::perConsult($read($number), $done), $this->small->inEachMonth($done), none: null);
        }

        return $table;
    }

    /**
     * @param  array<string, array<string, int>>  $seconds
     * @param  array<string, array<string, int>>  $done
     * @return array<string, array<string, int>>
     */
    private static function perConsult(array $seconds, array $done): array
    {
        $averages = [];
        foreach ($done as $month => $groups) {
            foreach ($groups as $group => $count) {
                $averages[$month][$group] = intdiv($seconds[$month][$group] ?? 0, $count);
            }
        }

        return $averages;
    }

    /**
     * @param  literal-string  $at
     * @return literal-string
     */
    private static function day(string $at): string
    {
        return "to_char({$at} AT TIME ZONE 'Asia/Dhaka', 'YYYY-MM-DD') AS day";
    }

    /** Read from the rows themselves and not from the numbers: the sums at the end hold the two against each other. */
    private function all(Ask $ask): Builder
    {
        $only = static function (Builder $query, string $at, string $mode) use ($ask): Builder {
            $query->where($at, '>=', $ask->span->begins())->where($at, '<', $ask->span->ends());
            foreach (['field' => 'b.speciality_id', 'mode' => $mode, 'kind' => 'b.kind'] as $part => $column) {
                isset($ask->only[$part]) && $query->where($column, $ask->only[$part]);
            }

            return $query;
        };

        $done = DB::table('consults as c')->join('bookings as b', 'b.id', '=', 'c.booking_id')->leftJoin('queue_entries as q', 'q.booking_id', '=', 'c.booking_id')
            ->where('c.status', 'closed')->whereIn('c.close_kind', ['signed', 'no_prescription'])
            ->select(['c.ended_at as at', 'c.id', 'b.number', 'b.speciality_id', 'c.doctor_id', 'c.mode', 'b.kind'])
            ->selectRaw(self::day('c.ended_at'))->selectRaw("'done' AS outcome, NULL::text AS by_side")
            ->selectRaw(ConsultNumber::KINDS['wait_seconds'].'::bigint AS wait_s')->selectRaw(ConsultNumber::KINDS['call_seconds'].'::bigint AS length_s');
        $absent = DB::table('no_show_records as n')->join('bookings as b', 'b.id', '=', 'n.booking_id')->whereNull('n.overridden_at')
            ->select(['n.detected_at as at', 'n.id', 'b.number', 'b.speciality_id', 'b.doctor_id', 'b.mode', 'b.kind'])
            ->selectRaw(self::day('n.detected_at'))->selectRaw("n.party || '_absent' AS outcome, NULL::text AS by_side, NULL::bigint AS wait_s, NULL::bigint AS length_s");
        $cancelled = DB::table('bookings as b')->where('b.status', 'cancelled')
            ->select(['b.cancelled_at as at', 'b.id', 'b.number', 'b.speciality_id', 'b.doctor_id', 'b.mode', 'b.kind'])
            ->selectRaw(self::day('b.cancelled_at'))->selectRaw('CASE WHEN '.AlertCallsNotHeld::IS." THEN 'alert_not_held' ELSE 'cancelled' END AS outcome, CASE WHEN NOT ".AlertCallsNotHeld::IS.' THEN '.BookingsCancelled::BY.' END AS by_side, NULL::bigint AS wait_s, NULL::bigint AS length_s');

        return $only($done, 'c.ended_at', 'c.mode')->unionAll($only($absent, 'n.detected_at', 'b.mode'))->unionAll($only($cancelled, 'b.cancelled_at', 'b.mode'));
    }
}
