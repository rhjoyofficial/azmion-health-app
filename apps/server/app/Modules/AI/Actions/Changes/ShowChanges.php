<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions\Changes;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Doctors\Http\Support\RosterView;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

/** What doctors made of the drafts of the AI in one month, for the medical lead: numbers, never a word (plan-WP-20 decision 21). */
final readonly class ShowChanges
{
    public const string PERMISSION = 'ai.draft_diffs.read';

    private const int DOCTORS = 50;

    public function __construct(private RosterView $doctors, private AuditLogger $audit, private Clock $clock) {}

    /** @return array<string, mixed> AdminAiChangesPage */
    public function handle(User $lead, ?string $month, ?string $after): array
    {
        $now = CarbonImmutable::parse(DhakaTime::date($this->clock->now()), DhakaTime::ZONE)->startOfMonth();
        $asked = $month !== null && preg_match('/\A20\d\d-(?:0[1-9]|1[0-2])\z/', $month) === 1 ? CarbonImmutable::parse("{$month}-01", DhakaTime::ZONE) : $now;
        $from = $asked->greaterThan($now) ? $now : $asked;
        $counted = static fn () => DB::table('ai_draft_diffs as c')->join('ai_drafts as d', 'd.id', '=', 'c.draft_id')->whereNotNull('d.for_doctor_id')
            ->where('c.computed_at', '>=', $from->utc())->where('c.computed_at', '<', $from->addMonth()->utc());
        $ids = $counted()->when($after !== null, fn ($query) => $query->where('d.for_doctor_id', '>', $after))->distinct()->orderBy('d.for_doctor_id')->limit(self::DOCTORS + 1)->pluck('d.for_doctor_id')->all();
        $shown = array_map(strval(...), array_slice($ids, 0, self::DOCTORS));
        $names = $shown === [] ? [] : $this->doctors->names($shown);
        $rows = $shown === [] ? [] : $counted()->whereIn('d.for_doctor_id', $shown)->groupBy('d.for_doctor_id', 'd.kind')->orderBy('d.for_doctor_id')->orderBy('d.kind')
            ->selectRaw('d.for_doctor_id, d.kind, count(*) AS drafts, sum(c.kept_count) AS kept, sum(c.edited_count) AS edited, sum(c.removed_count) AS removed, sum(c.added_count) AS added')->get()
            ->map(static fn (stdClass $row): array => [
                'doctorName' => $names[$row->for_doctor_id] ?? '', 'kind' => $row->kind, 'drafts' => (int) $row->drafts,
                'kept' => (int) $row->kept, 'edited' => (int) $row->edited, 'removed' => (int) $row->removed, 'added' => (int) $row->added,
            ])->all();
        $this->audit->audit('ai.changes_read', $lead, after: ['month' => $from->format('Y-m')]);
        $at = static fn (CarbonImmutable $one): string => '/admin/ai/changes?month='.$one->format('Y-m');

        return [
            'month' => $from->format('Y-m'), 'previousUrl' => $at($from->subMonth()), 'nextUrl' => $from->lessThan($now) ? $at($from->addMonth()) : null,
            'rows' => $rows, 'moreUrl' => count($ids) > self::DOCTORS ? $at($from).'&after='.end($shown) : null,
        ];
    }
}
