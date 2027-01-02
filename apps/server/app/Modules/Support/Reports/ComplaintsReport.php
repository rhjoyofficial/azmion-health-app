<?php

declare(strict_types=1);

namespace App\Modules\Support\Reports;

use App\Core\Reports\Ask;
use App\Core\Reports\Column;
use App\Core\Reports\HiddenCells;
use App\Core\Reports\HidesSmall;
use App\Core\Reports\MonthTable;
use App\Core\Reports\Numbers;
use App\Core\Reports\Part;
use App\Core\Reports\Report;
use App\Core\Reports\RowPieces;
use App\Core\Reports\Sight;
use App\Core\Reports\SmallCells;
use App\Core\Reports\Unit;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Support\PermissionSet;
use App\Modules\Support\Support\ComplaintReaders;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The complaints that came in a time (plan-WP-24 decision 6): by topic, still open, answered in time or late, and how many days it took.
 * Whoever sees rows sees those of the own list and no others (ComplaintReaders). Never a name and never a word of one.
 */
final readonly class ComplaintsReport implements Report
{
    public const array TOPICS = ['doctor_conduct', 'staff_conduct', 'prescription', 'no_show', 'payment', 'refund', 'technical', 'privacy', 'other'];

    /** Column => which complaints it counts. Together they are all. */
    private const array ENDS = [
        'open' => 'c.resolved_at IS NULL',
        'in_time' => 'c.resolved_at <= c.due_at',
        'late' => 'c.resolved_at > c.due_at',
    ];

    /** Days of Dhaka from the day it came to the day it was answered. */
    private const string DAYS = "(c.resolved_at AT TIME ZONE 'Asia/Dhaka')::date - (c.created_at AT TIME ZONE 'Asia/Dhaka')::date";

    public function __construct(private PermissionSet $permissions, private ComplaintReaders $readers, private Numbers $numbers, private HidesSmall $small) {}

    public function key(): string
    {
        return 'complaints';
    }

    public function sight(User $user): ?Sight
    {
        return Sight::of($this->permissions->rolesFor($user), ['OPS', 'ADM'], ['ML', 'APR']);
    }

    public function narrows(Sight $sight): array
    {
        return [Part::Topic->value => self::topics()];
    }

    public function columns(Sight $sight): array
    {
        return $sight === Sight::Rows
            ? [new Column('day', Unit::Day), new Column('complaint'), new Column('topic'), new Column('state'), new Column('came', Unit::Count, adds: true),
                ...array_map(static fn (string $key): Column => new Column($key, Unit::Count, adds: true), array_keys(self::ENDS)), new Column('days_needed', Unit::Count)]
            : [new Column('month', Unit::Month), new Column('topic'), new Column('came', Unit::Count, adds: true),
                ...array_map(static fn (string $key): Column => new Column($key, Unit::Count), array_keys(self::ENDS)), new Column('days_average', Unit::Count)];
    }

    public function rows(Ask $ask): iterable
    {
        if ($ask->sight === Sight::Sums) {
            yield from $this->table($ask)->rows();

            return;
        }
        $cases = $this->cases($ask)->select(['c.created_at as at', 'c.id', 'c.number', 'c.category', 'c.status'])
            ->selectRaw("to_char(c.created_at AT TIME ZONE 'Asia/Dhaka', 'YYYY-MM-DD') AS day")->selectRaw(self::DAYS.' AS days');
        foreach (self::ENDS as $key => $is) {
            $cases->selectRaw("(coalesce({$is}, false))::int AS is_{$key}");
        }
        foreach (RowPieces::of($cases) as $row) {
            /** @var object{day: string, number: string, category: string, status: string, days: int|null, is_open: int, is_in_time: int, is_late: int} $row */
            yield ['day' => $row->day, 'complaint' => $row->number, 'topic' => Words::get("complaints_desk.topic.{$row->category}"), 'state' => Words::get("complaints_desk.state.{$row->status}"),
                'came' => 1, ...array_map(static fn (string $key): int => (int) $row->{"is_{$key}"}, array_combine(array_keys(self::ENDS), array_keys(self::ENDS))),
                'days_needed' => $row->days === null ? null : (int) $row->days];
        }
    }

    public function sums(Ask $ask): array
    {
        if ($ask->sight === Sight::Sums) {
            return $this->table($ask)->sums(['came']);
        }
        $sums = ['came' => $this->cases($ask)->count()];
        foreach (self::ENDS as $key => $is) {
            $sums[$key] = $this->cases($ask)->whereRaw($is)->count();
        }

        return $sums;
    }

    private function table(Ask $ask): MonthTable
    {
        $came = MonthTable::of($this->numbers->get('complaints_came')->of($ask->span, [Part::Month, Part::Topic]), Part::Topic);
        $hidden = $this->small->inEachMonth($came);

        $cells = $ends = [];
        $rows = DB::table('complaints as c')->where('c.created_at', '>=', $ask->span->begins())->where('c.created_at', '<', $ask->span->ends())
            ->selectRaw("to_char(c.created_at AT TIME ZONE 'Asia/Dhaka', 'YYYY-MM') AS month, c.category AS topic, avg(".self::DAYS.') AS days')->groupByRaw('1, 2');
        foreach (self::ENDS as $key => $is) {
            $rows->selectRaw("count(*) FILTER (WHERE {$is}) AS is_{$key}");
        }
        foreach ($rows->get() as $row) {
            $parts = array_map(static fn (string $key): int => (int) $row->{"is_{$key}"}, array_combine(array_keys(self::ENDS), array_keys(self::ENDS)));
            foreach ($parts as $key => $count) {
                $cells[$key][$row->month][$row->topic] = $count;
            }
            $cells['days_average'][$row->month][$row->topic] = $row->days === null ? null : (int) round((float) $row->days);
            // They add up to the number beside them, so one small one takes all three along.
            if ($hidden[$row->month]->hides($row->topic) || SmallCells::in($parts, $this->small->min())->groups !== []) {
                $ends[$row->month][] = $row->topic;
            }
        }
        $endsHidden = array_map(static fn (array $topics): HiddenCells => new HiddenCells($topics, true), $ends);

        $table = (new MonthTable('topic', self::topics(), $ask->only['topic'] ?? null))->column('came', $came, $hidden);
        foreach (array_keys(self::ENDS) as $key) {
            $table->column($key, $cells[$key] ?? [], $endsHidden);
        }

        return $table->column('days_average', $cells['days_average'] ?? [], $endsHidden, none: null);
    }

    /** @return array<string, string> */
    private static function topics(): array
    {
        return array_combine(self::TOPICS, array_map(static fn (string $topic): string => Words::get("complaints_desk.topic.{$topic}"), self::TOPICS));
    }

    private function cases(Ask $ask): Builder
    {
        return DB::table('complaints as c')->whereIn('c.id', $this->readers->listed($ask->by)->select('id')->toBase())
            ->where('c.created_at', '>=', $ask->span->begins())->where('c.created_at', '<', $ask->span->ends())
            ->when(isset($ask->only['topic']), static fn (Builder $query): Builder => $query->where('c.category', $ask->only['topic'] ?? ''));
    }
}
