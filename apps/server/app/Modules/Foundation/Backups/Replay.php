<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Backups;

use App\Core\Audit\AuditActorReader;
use App\Core\Audit\AuditLogger;
use App\Core\Database\Casts\PgArray;
use App\Core\DataRights\ErasesAgain;
use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\HealthRecord\HealthRecordYears;
use App\Core\DataRights\Retention\RetentionNight;
use App\Core\DataRights\Retention\RetentionPlan;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\People\Contracts\HeldPeople;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Models\BackupRun;
use App\Modules\Foundation\Retention\FormerLogins;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * After a restore: what was deleted since the copy is deleted again, and everybody is signed out (plan-WP-25 decisions 14 and 15). Says what is
 * still there, and whether the app may open. It can be run again until it may.
 *
 * Three kinds of lines. "tombstoned": the module that buries such a record does it again, by the rules it names; a record that moved, or a rule nobody
 * knows, is left for a person to do by hand. "deleted": the jobs go by time and take the same rows again. "anonymised": done again with the
 * record they belong to or by the same jobs; what has no new line in the log afterwards is counted as not done.
 */
final readonly class Replay
{
    /** The setting whose job erases people: it would text them once more. */
    private const string PEOPLE = 'retention.accounts.years_after_close';

    public function __construct(
        private RestoreDoor $door,
        private OutsideLog $outside,
        private BackupBook $book,
        private EraseLoginAgain $logins,
        private FileStore $files,
        private HeldPeople $held,
        private RetentionPlan $plan,
        private RetentionNight $night,
        private Dispatcher $bus,
        private Kernel $console,
        private Container $app,
        private AuditLogger $audit,
        private AuditActorReader $trail,
        private Clock $clock,
    ) {}

    /**
     * @param  CarbonImmutable  $stoppedAt  when the lost system took its last request
     * @param  array{by: User, reason: string}|null  $confirmed  an admin who opens although not everything is known or gone
     *
     * @throws OutsideLogBroken nothing was done
     * @throws OutsideLogAway nothing was done
     * @throws BackupRefused another replay is going on
     */
    public function run(CarbonImmutable $stoppedAt, ?array $confirmed): ReplayResult
    {
        $lost = $this->door->lost();
        $highest = $this->door->highestOfAWhole();
        // Only what lies outside is a witness for the last minutes. The audit trail in here is none: we write in it too.
        $knownUntil = $this->outside->knowsUntil() ?? CarbonImmutable::createFromTimestamp(0);
        $run = $this->book->begin(BackupBook::REPLAY, 'database');
        $first = $this->firstOfThisRestore($run, $stoppedAt);

        $buried = $this->buried($lost, $confirmed['by'] ?? null);
        // What a record that stays took with it the first time stays too, its files as well.
        $rest = self::without($lost, $buried['stays'] + $buried['broken']);
        $this->files($rest);
        $broken = $this->jobs(self::wentBy($rest));
        $this->signEverybodyOut();

        $emptied = $this->notEmptiedAgain($rest, (string) ($first->row_counts['began'] ?? ''));
        $left = $this->stillThere($rest);
        $result = new ReplayResult(
            lost: count($lost), erased: $buried['erased'], held: $buried['held'], waiting: $buried['waiting'], byHand: $buried['by_hand'], failed: $this->stillStanding(self::without($lost, $buried['stays'])),
            left: array_map(count(...), $left), emptied: array_map(count(...), $emptied), broken: $broken,
            copyUntil: $first->data_until, unknownFrom: $knownUntil->lessThan($stoppedAt) ? $knownUntil : null, stoppedAt: $stoppedAt,
        );
        $opens = $result->isClean() || ($confirmed !== null && $result->mayBeConfirmed());
        // What still stands here gets no line that says it is gone: other clean-ups ask the log.
        $done = array_filter($rest, static fn (array $line): bool => ! in_array($line['record'], ($line['method'] === 'deleted' ? $left : $emptied)[(string) $line['type']] ?? [], true));
        DB::transaction(function () use ($run, $done, $highest, $result, $opens, $confirmed): void {
            if ($opens) {
                $this->writeBack(array_values($done));
            }
            $this->book->replayIsDone($run->id, $result->toArray() + ['timeline' => RestoreDoor::timeline(), 'outside' => $highest, 'confirmed_by' => $result->isClean() ? null : $confirmed['by']->id ?? null], $opens);
            $this->audit->audit('restore.replayed', $run, after: ['opens' => $opens], reason: $result->isClean() ? null : $confirmed['reason'] ?? null);
        });

        return $result->thatOpens($opens);
    }

    /**
     * The first replay of this restore keeps what was true before anything of ours wrote: how far the copy reaches (the last line of the audit trail
     * from the time the system still ran), and from when a new line in the deletion log is one of ours. The later ones read it there.
     */
    private function firstOfThisRestore(BackupRun $run, CarbonImmutable $stoppedAt): BackupRun
    {
        $opened = BackupRun::query()->where('kind', BackupBook::REPLAY)->where('status', 'ok')->orderByDesc('started_at')->orderByDesc('id')->first();
        $first = BackupRun::query()->where('kind', BackupBook::REPLAY)->when($opened !== null, fn ($query) => $query->where('started_at', '>=', $opened?->started_at)->where('id', '>', $opened?->id))
            ->whereNotNull('row_counts')->orderBy('started_at')->orderBy('id')->first();
        if ($first !== null) {
            return $first;
        }
        $run->forceFill([
            'data_until' => $this->trail->lastBefore($stoppedAt),
            'row_counts' => ['began' => (string) DB::scalar('SELECT now()')],
        ])->save();

        return $run;
    }

    /**
     * The login comes last: the action of a person or an application empties it too.
     *
     * @param  list<array<string, mixed>>  $lost
     * @param  User|null  $confirmedBy  who opens the app with what is left
     * @return array{erased: int, held: list<string>, waiting: list<string>, by_hand: list<string>, stays: array<string, true>, broken: array<string, true>} the last two:
     *                                                                                                                                                       ids of lines, of a record and of what hangs on it
     */
    private function buried(array $lost, ?User $confirmedBy): array
    {
        $again = [];
        foreach ($this->app->tagged(ErasesAgain::TAG) as $one) {
            /** @var ErasesAgain $one */
            $again[$one->type()] = $one;
        }
        $rules = array_map(static fn (ErasesAgain $one): array => $one->rules(), $again);
        $rules[EraseLoginAgain::TYPE] = array_merge([FormerLogins::SETTING], ...array_values($rules));
        $runs = [];
        foreach ($lost as $line) {
            $runs[(string) $line['run']][] = $line;
        }

        $done = ['erased' => 0, 'held' => [], 'waiting' => [], 'by_hand' => [], 'stays' => [], 'broken' => []];
        $isLogin = static fn (array $line): bool => $line['type'] === EraseLoginAgain::TYPE;
        $lines = self::tombstoned($lost);
        $waiting = array_values(array_filter($lines, static fn (array $line): bool => ! $isLogin($line)));
        // Whoever waits is asked again as long as somebody else went meanwhile: children before the last adult, other adults before the holder.
        // First without the word of an admin, then with it, where one confirmed.
        foreach ($confirmedBy === null ? [null] : [null, $confirmedBy] as $by) {
            do {
                [$asked, $waiting, $before] = [$waiting, [], $done['erased']];
                foreach ($asked as $line) {
                    if (! $this->bury($line, $runs[(string) $line['run']], $again, $rules, $by, false, $done)) {
                        $waiting[] = $line;
                    }
                }
            } while ($waiting !== [] && $done['erased'] > $before);
        }
        foreach ([...$waiting, ...array_filter($lines, $isLogin)] as $line) {
            $this->bury($line, $runs[(string) $line['run']], $again, $rules, $confirmedBy, true, $done);
        }

        return $done;
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  list<array<string, mixed>>  $run  all lines of its run
     * @param  array<string, ErasesAgain>  $again
     * @param  array<string, list<string>>  $rules
     * @param  bool  $isLast  who has to wait is written down; before that they are only told apart
     * @param  array{erased: int, held: list<string>, waiting: list<string>, by_hand: list<string>, stays: array<string, true>, broken: array<string, true>}  $done
     * @return bool false: this one has to wait, and is asked again
     */
    private function bury(array $line, array $run, array $again, array $rules, ?User $confirmedBy, bool $isLast, array &$done): bool
    {
        [$type, $id, $rule] = [(string) $line['type'], (string) $line['record'], (string) $line['rule']];
        // Made and erased after the copy, or done by an earlier line: there is nothing to do. A login goes with its person: also when that one stays.
        if (! isset($rules[$type]) || isset($done['stays'][$line['id']]) || isset($done['broken'][$line['id']]) || ! $this->stands($type, $id)) {
            return true;
        }
        if (! in_array($rule, $rules[$type], true)) {
            $done['by_hand'][] = "{$type} {$id}: {$rule}";
            $done['stays'] += $this->withAllOf($line, $run, $again[$type] ?? null);

            return true;
        }
        try {
            $with = new ErasureRun((string) $line['trigger'], $rule, (string) $line['value'], (string) Str::uuid7());
            $outcome = $type === EraseLoginAgain::TYPE ? $this->logins->eraseAgain($id, $with) : $again[$type]->eraseAgain($id, $with, $confirmedBy);
        } catch (Throwable $stopped) {
            report($stopped);
            $done['broken'] += $this->withAllOf($line, $run, $again[$type] ?? null);

            return true;
        }
        if ($outcome->isBuried()) {
            $done['erased']++;

            return true;
        }
        $isWaiting = $outcome->state === 'waiting';
        if ($isWaiting && ! $isLast) {
            return false;
        }
        $done[$isWaiting ? 'waiting' : 'held'][] = $outcome->why === null ? "{$type} {$id}" : "{$type} {$id}: {$outcome->why}";
        $done['stays'] += $this->withAllOf($line, $run, $again[$type] ?? null);

        return true;
    }

    /**
     * The line of a record that stays, and the lines of what hangs on it. A run that buried one record is all of it. A night buries many applications in
     * one run, and there the module says what belongs to whom.
     *
     * @param  array<string, mixed>  $line
     * @param  list<array<string, mixed>>  $run  all lines of its run
     * @return array<string, true> ids of lines
     */
    private function withAllOf(array $line, array $run, ?ErasesAgain $module): array
    {
        $own = [(string) $line['id'] => true];
        if ($line['type'] === EraseLoginAgain::TYPE) {
            return $own + self::hanging($run, $this->logins->hangsOn((string) $line['record']));
        }
        if ($module === null) {
            return $own;
        }
        $records = array_unique(array_map(static fn (array $of): string => "{$of['type']} {$of['record']}",
            array_filter(self::tombstoned($run), static fn (array $of): bool => $of['type'] !== EraseLoginAgain::TYPE)));
        $with = count($records) === 1 ? null : $module->hangsOn((string) $line['record']);

        return $own + ($with === null ? array_fill_keys(array_map(strval(...), array_column($run, 'id')), true) : self::hanging($run, $with));
    }

    /**
     * @param  list<array<string, mixed>>  $run
     * @param  array<string, list<string>>  $with  table => ids
     * @return array<string, true> ids of lines
     */
    private static function hanging(array $run, array $with): array
    {
        $own = [];
        foreach ($run as $of) {
            if (in_array($of['record'], $with[(string) $of['type']] ?? [], true)) {
                $own[(string) $of['id']] = true;
            }
        }

        return $own;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, true>  $ids
     * @return list<array<string, mixed>>
     */
    private static function without(array $lines, array $ids): array
    {
        return array_values(array_filter($lines, static fn (array $line): bool => ! isset($ids[(string) $line['id']])));
    }

    /**
     * Every record that was buried is looked at, whoever should have done it again.
     *
     * @param  list<array<string, mixed>>  $lost
     * @return list<string>
     */
    private function stillStanding(array $lost): array
    {
        $standing = [];
        foreach (self::tombstoned($lost) as $line) {
            if ($this->stands((string) $line['type'], (string) $line['record'])) {
                $standing[] = "{$line['type']} {$line['record']}";
            }
        }

        return array_values(array_unique($standing));
    }

    private function stands(string $table, string $id): bool
    {
        $columns = DB::table('information_schema.columns')->where('table_schema', 'public')->where('table_name', $table)->whereIn('column_name', ['id', 'erased_at'])->pluck('column_name')->all();

        return in_array('id', $columns, true) && DB::table($table)->where('id', $id)->when(in_array('erased_at', $columns, true), fn ($query) => $query->whereNull('erased_at'))->exists();
    }

    /**
     * @param  list<array<string, mixed>>  $lost
     * @return list<array<string, mixed>>
     */
    private static function tombstoned(array $lost): array
    {
        return array_values(array_filter($lost, static fn (array $line): bool => $line['method'] === 'tombstoned'));
    }

    /**
     * The words that were taken out after the copy, stand here again, and have no new line that says they went once more.
     *
     * @param  list<array<string, mixed>>  $lost
     * @return array<string, list<string>> table => ids
     */
    private function notEmptiedAgain(array $lost, string $since): array
    {
        $ids = [];
        foreach ($lost as $line) {
            if ($line['method'] === 'anonymised') {
                $ids[(string) $line['type']][(string) $line['record']] = true;
            }
        }
        $withId = $this->tablesWithId(array_keys($ids));
        $left = [];
        foreach ($ids as $table => $records) {
            $some = PgArray::literal(array_keys($records));
            $again = DB::table('deletion_logs')->where('data_type', $table)->where('method', 'anonymised')->where('created_at', '>=', $since)->whereRaw('record_id = ANY (?::uuid[])', [$some])->pluck('record_id')->all();
            // A table without an id of its own cannot be asked: what has no new line counts as not done.
            $here = in_array($table, $withId, true) ? DB::table($table)->whereRaw('id = ANY (?::uuid[])', [$some])->pluck('id')->all() : array_keys($records);
            $rest = array_values(array_diff(array_map(strval(...), $here), array_map(strval(...), $again)));
            if ($rest !== []) {
                $left[$table] = $rest;
            }
        }

        return $left;
    }

    /**
     * @param  list<string>  $tables
     * @return list<string>
     */
    private function tablesWithId(array $tables): array
    {
        return array_map(strval(...), array_column(DB::select("SELECT c.table_name AS name FROM information_schema.columns c WHERE c.table_schema = 'public' AND c.column_name = 'id' AND c.data_type = 'uuid' AND c.table_name = ANY (?::text[])",
            [PgArray::literal($tables)]), 'name'));
    }

    /** @param  list<array<string, mixed>>  $lost */
    private function files(array $lost): void
    {
        $ids = array_column(array_filter($lost, static fn (array $line): bool => $line['type'] === 'files' && $line['method'] === 'deleted'), 'record');
        foreach (array_chunk($ids, 500) as $some) {
            // A job took it then; the hold may be back since.
            foreach (StoredFile::query()->whereIn('id', $some)->whereNull('deleted_at')->whereRaw('NOT '.$this->held->sql('files.owner_person_id', 'files.uploaded_by'))->get() as $file) {
                rescue(fn () => $this->files->delete($file, 'restore'));
            }
        }
    }

    /**
     * The jobs of the night go by time, so they take the same rows again. Not the one that erases people: it would text them once more.
     *
     * @param  array<string, int>  $gone  how much the log outside says went by each setting
     * @return list<string> what broke
     */
    private function jobs(array $gone): array
    {
        $broken = [];
        $jobs = array_diff_key($this->plan->jobs(), [self::PEOPLE => true, 'retention.backups.days' => true]);
        foreach (array_unique($jobs) as $job) {
            try {
                class_exists($job) ? $this->bus->dispatchSync($this->app->make($job, $this->plan->madeWith($job))) : $this->console->call($job);
            } catch (Throwable $stopped) {
                report($stopped);
                $broken[] = class_basename($job);
            }
        }
        foreach ($this->night->run(gone: $gone) as $run) {
            if ($run->status === 'failed') {
                $broken[] = $run->rule;
            }
        }

        return $broken;
    }

    /**
     * How much went by each setting, in what its rule counts: the end of health records counts people, every other rule rows.
     *
     * @param  list<array<string, mixed>>  $lost
     * @return array<string, int>
     */
    private static function wentBy(array $lost): array
    {
        $gone = [];
        foreach ($lost as $line) {
            $gone[(string) $line['rule']][(string) $line[$line['rule'] === HealthRecordYears::RULE ? 'person' : 'record']] = true;
        }

        return array_map(count(...), $gone);
    }

    /**
     * @param  list<array<string, mixed>>  $lost
     * @return array<string, list<string>> table => ids of rows that were deleted and are here again
     */
    private function stillThere(array $lost): array
    {
        $ids = [];
        foreach ($lost as $line) {
            if ($line['method'] === 'deleted') {
                $ids[(string) $line['type']][] = (string) $line['record'];
            }
        }
        $left = [];
        foreach ($this->tablesWithId(array_keys($ids)) as $table) {
            $rows = DB::table($table)->whereRaw('id = ANY (?::uuid[])', [PgArray::literal($ids[$table])])
                ->when($table === 'files', fn ($query) => $query->whereNull('deleted_at'))->pluck('id')->map(strval(...))->all();
            if ($rows !== []) {
                $left[$table] = array_values($rows);
            }
        }

        return $left;
    }

    /** A device that was signed out after the copy would be signed in again; nobody can say which, so all of them go. */
    private function signEverybodyOut(): void
    {
        DB::table('sessions')->delete();
        DB::table('personal_access_tokens')->delete();
        $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
        DB::table('device_sessions')->whereNull('revoked_at')->update([
            'revoked_at' => $now, 'trust_token_hash' => null, 'trusted_at' => null, 'push_token_enc' => null, 'voip_token_enc' => null, 'step_up_at' => null, 'updated_at' => $now,
        ]);
    }

    /**
     * The deletions of the lost time stand in the log again, as they stood in it.
     *
     * @param  list<array<string, mixed>>  $lost
     */
    private function writeBack(array $lost): void
    {
        foreach (array_chunk($lost, 500) as $some) {
            DB::table('deletion_logs')->insertOrIgnore(array_map(static fn (array $line): array => [
                'id' => $line['id'], 'data_type' => $line['type'], 'record_id' => $line['record'], 'person_id' => $line['person'], 'method' => $line['method'], 'trigger' => $line['trigger'],
                'rule_key' => $line['rule'], 'rule_value' => $line['value'], 'files_deleted' => $line['files'], 'job_run_id' => $line['run'], 'deleted_at' => $line['at'],
            ], $some));
        }
    }
}
