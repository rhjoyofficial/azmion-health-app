<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Audit\AuditRowHash;
use App\Core\Database\Casts\PgArray;
use App\Core\Http\PublicUrl;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Contracts\AuditActorLabels;
use App\Models\User;
use App\Modules\Accounts\Support\PatientIds;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Who of the office looked at recordings in a month (plan-WP-24 decision 19): how often, on which basis, and how many of these looks no
 * decision followed. Numbers alone. Patients and the doctor of the consult watch their own; they are not counted.
 */
final class ListRecordingViews
{
    private const int ROWS = 50;

    private const string PAGE = '/admin/recording-views';

    /** Written as in the index `recording_access_logs_office_index`, which holds these looks alone. */
    private const string BY_THE_OFFICE = "v.purpose NOT IN ('patient_replay', 'consult_doctor')";

    public function __construct(private readonly Clock $clock, private readonly PatientIds $patients, private readonly AuditActorLabels $labels) {}

    /** @return array<string, mixed> AdminRecordingViewsPage */
    public function handle(User $reader, Request $request): array
    {
        $now = CarbonImmutable::parse(DhakaTime::date($this->clock->now()), DhakaTime::ZONE)->startOfMonth();
        $month = $request->query('month');
        $asked = is_string($month) && preg_match('/\A20\d\d-(?:0[1-9]|1[0-2])\z/', $month) === 1 ? CarbonImmutable::parse("{$month}-01", DhakaTime::ZONE) : $now;
        $from = $asked->greaterThan($now) ? $now : $asked;
        $page = $request->query('page');
        $page = is_string($page) && preg_match('/\A[1-9]\d{0,4}\z/', $page) === 1 ? (int) $page : 1;

        $found = $this->views($reader, $from)->groupBy('v.user_id', 'v.purpose')->orderByRaw('count(*) DESC')->orderBy('v.user_id')->orderBy('v.purpose')
            ->offset(($page - 1) * self::ROWS)->limit(self::ROWS + 1)
            ->selectRaw('v.user_id, v.purpose, count(*) AS views, count(DISTINCT v.recording_id) AS recordings, count(*) FILTER (WHERE NOT '.self::DECIDED.') AS undecided')->get();
        $shown = $found->take(self::ROWS)->values();
        $names = $this->labels->labels(array_values($shown->map(static fn (stdClass $row): array => ['user_id' => (string) $row->user_id, 'role' => null])->all()));
        $at = static fn (CarbonImmutable $one, int $number = 1): string => PublicUrl::to(self::PAGE).'?month='.$one->format('Y-m').($number === 1 ? '' : "&page={$number}");

        return [
            'month' => $from->format('Y-m'),
            'previousUrl' => $at($from->subMonth()),
            'nextUrl' => $from->lessThan($now) ? $at($from->addMonth()) : null,
            'rows' => ['data' => $shown->map(static fn (stdClass $row, int $index): array => [
                'staff' => $names[$index] ?? '', 'basis' => (string) $row->purpose, 'views' => (int) $row->views, 'recordings' => (int) $row->recordings, 'undecided' => (int) $row->undecided,
            ])->all()],
            'beforeUrl' => $page > 1 ? $at($from, $page - 1) : null,
            'moreUrl' => $found->count() > self::ROWS ? $at($from, $page + 1) : null,
        ];
    }

    /** Was the case of this look decided after it? A look without a case has no decision to wait for, so it counts as one without. */
    private const string DECIDED = <<<'SQL'
        CASE v.basis_type
            WHEN 'quality_sample' THEN EXISTS (SELECT 1 FROM quality_reviews q WHERE q.id = v.basis_id AND q.done_at >= v.started_at)
            WHEN 'complaint' THEN EXISTS (SELECT 1 FROM complaints c WHERE c.id = v.basis_id AND c.resolved_at >= v.started_at)
            WHEN 'incident' THEN EXISTS (SELECT 1 FROM incidents i WHERE i.id = v.basis_id AND i.closed_at >= v.started_at)
            WHEN 'recording_request' THEN EXISTS (SELECT 1 FROM recording_requests r WHERE r.id = v.basis_id AND COALESCE(r.delivered_at, r.closed_at) >= v.started_at)
            ELSE false
        END
        SQL;

    /** The looks of the month, without those at a recording of the reader's own side: nobody learns there that somebody watched them. */
    private function views(User $reader, CarbonImmutable $from): Builder
    {
        $own = $this->patients->sideOf($reader)['persons'];

        return DB::table('recording_access_logs as v')
            ->where('v.started_at', '>=', AuditRowHash::time($from))->where('v.started_at', '<', AuditRowHash::time($from->addMonth()))
            ->whereRaw(self::BY_THE_OFFICE)
            ->when($own !== [], static fn (Builder $query) => $query->whereNotExists(static fn (Builder $mine) => $mine->selectRaw('1')->from('recordings as r')
                ->join('consults as c', 'c.id', '=', 'r.consult_id')->whereColumn('r.id', 'v.recording_id')->whereRaw('c.person_id = ANY (?::uuid[])', [PgArray::literal($own)])));
    }
}
