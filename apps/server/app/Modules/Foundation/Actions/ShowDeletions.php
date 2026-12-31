<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Auth\Contracts\AccountDisplayName;
use App\Core\DataRights\Retention\Models\RetentionRun;
use App\Core\DataRights\Retention\RetentionNight;
use App\Core\DataRights\Retention\RetentionRule;
use App\Core\DataRights\Retention\RetentionRules;
use App\Core\DataRights\Retention\RetentionTerm;
use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Foundation\Models\DeletionLog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * AD-58, what was deleted and what the next night will take (plan-WP-25, "Pages and routes"). Ids, kinds and rules only: nothing here
 * says whose row it was.
 */
final readonly class ShowDeletions
{
    public const string KEY = 'foundation.backups.read_status';

    /** Counting reads whole tables; ten minutes old is good enough for "the next night". */
    private const int COUNT_SECONDS = 600;

    public function __construct(
        private RetentionRules $rules,
        private SettingsService $settings,
        private AccountDisplayName $names,
        private Clock $clock,
    ) {}

    /** @return array<string, mixed> DeletionsPage */
    public function handle(Request $request): array
    {
        $next = $this->nextNight();
        $mayRelease = $request->user()?->can(ReleaseRetentionRun::KEY) === true;

        return [
            'rules' => array_map(fn (RetentionRule $rule): array => $this->rule($rule, $next, $mayRelease), array_values($this->rules->all())),
            'rows' => $this->rows($request)->toArray(),
            'kinds' => self::different('data_type'),
            'ruleKeys' => self::different('rule_key'),
            'nextNight' => DhakaTime::toDhaka($next)->toIso8601String(),
        ];
    }

    private function nextNight(): CarbonImmutable
    {
        $today = DhakaTime::fromDhaka(DhakaTime::date($this->clock->now()).' '.RetentionNight::AT);

        return $today->greaterThan($this->clock->now()) ? $today : $today->addDay();
    }

    /** @return array<string, mixed> DeletionRule */
    private function rule(RetentionRule $rule, CarbonImmutable $next, bool $mayRelease): array
    {
        $value = $this->settings->int($rule->setting());
        $term = new RetentionTerm($rule->setting(), $value, $next);
        [$due, $held] = Cache::remember("retention.next:{$rule->key()}:{$value}:{$term->beforeSql()}", self::COUNT_SECONDS, static function () use ($rule, $term): array {
            $count = $rule->count($term);

            return [$count->due, $count->held];
        });
        $last = RetentionRun::query()->where('rule', $rule->key())->orderByDesc('started_at')->orderByDesc('id')->first();

        return [
            'rule' => $rule->key(),
            'keeps' => $value,
            'unit' => RetentionTerm::isInDays($rule->setting()) ? 'days' : 'years',
            'dueNext' => $due,
            'heldNext' => $held,
            'last' => $last === null ? null : $this->run($last, $mayRelease),
        ];
    }

    /** @return array<string, mixed> DeletionRun */
    private function run(RetentionRun $run, bool $mayRelease): array
    {
        $by = $run->released_by === null ? null : User::query()->find($run->released_by);

        return [
            'id' => $run->id,
            'status' => $run->status,
            'reason' => $run->reason,
            'startedAt' => DhakaTime::toDhaka($run->started_at)->toIso8601String(),
            'due' => $run->due,
            'held' => $run->held,
            'deleted' => $run->deleted,
            'releasedAt' => $run->released_at === null ? null : DhakaTime::toDhaka($run->released_at)->toIso8601String(),
            'releasedByName' => $by === null ? null : $this->names->for($by),
            'releaseReason' => $run->release_reason,
            'releaseUrl' => $mayRelease && $run->status === 'stopped' && $run->released_at === null ? "/admin/deletions/runs/{$run->id}/release" : null,
        ];
    }

    /** @return Paginated<array<string, mixed>> DeletionRow */
    private function rows(Request $request): Paginated
    {
        /** @var Paginated<array<string, mixed>> $rows */
        $rows = ListQuery::from($request)->defaultSort('-deleted_at')->filters([
            'kind' => 'data_type',
            'rule' => 'rule_key',
            'day' => fn (Builder $query, string $day): Builder => $query->where('deleted_at', '>=', self::start($day))->where('deleted_at', '<', self::start($day)->addDay()),
            'run' => fn (Builder $query, string $run): Builder => $query->where('job_run_id', Str::isUuid($run) ? $run : throw InvalidListQuery::field('filter.run', 'This is not the id of a run.')),
        ])->cursor(DeletionLog::query())->through(static fn (DeletionLog $line): array => [
            'id' => $line->id,
            'at' => DhakaTime::toDhaka($line->deleted_at)->toIso8601String(),
            'kind' => $line->data_type,
            'recordId' => $line->record_id,
            'method' => $line->method,
            'rule' => $line->rule_key,
            'ruleValue' => $line->rule_value,
            'files' => $line->files_deleted,
        ]);

        return $rows;
    }

    private static function start(string $day): CarbonImmutable
    {
        try {
            return DhakaTime::fromDhaka(preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $day) === 1 ? "{$day} 00:00" : throw new InvalidArgumentException);
        } catch (InvalidArgumentException) {
            throw InvalidListQuery::field('filter.day', 'Send a day as 2027-01-31.');
        }
    }

    /**
     * The different words in one column of the log, one step through its index for each: the log grows for years.
     *
     * @param  'data_type'|'rule_key'  $column
     * @return list<string>
     */
    private static function different(string $column): array
    {
        return array_values(array_map(static fn (mixed $row): string => (string) data_get($row, 'word'), DB::select("WITH RECURSIVE words AS (
                (SELECT {$column} AS word FROM deletion_logs ORDER BY {$column} LIMIT 1)
                UNION ALL
                SELECT (SELECT l.{$column} FROM deletion_logs l WHERE l.{$column} > w.word ORDER BY l.{$column} LIMIT 1) FROM words w WHERE w.word IS NOT NULL
            ) SELECT word FROM words WHERE word IS NOT NULL ORDER BY word")));
    }
}
