<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Backups;

use App\Core\Audit\AuditLogger;
use App\Core\Database\Casts\PgArray;
use App\Core\DataRights\ErasesAgain;
use App\Core\DataRights\Retention\RetentionNight;
use App\Core\DataRights\Retention\RetentionPlan;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Time\Clock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * After a restore: what was deleted since the copy is deleted again, and everybody is signed out (plan-WP-25 decisions 14 and 15). Says what is
 * still there, and whether the app may open. It can be run again until it may.
 *
 * What a job only emptied (a number, a word) is emptied again by the same job, because it goes by time; that is not compared line by line.
 */
final readonly class Replay
{
    /** The setting whose job erases people. */
    private const string PEOPLE = 'retention.accounts.years_after_close';

    public function __construct(
        private RestoreDoor $door,
        private OutsideLog $outside,
        private BackupBook $book,
        private ErasesAgain $erasure,
        private FileStore $files,
        private RetentionPlan $plan,
        private RetentionNight $night,
        private Dispatcher $bus,
        private Kernel $console,
        private Container $app,
        private AuditLogger $audit,
        private Clock $clock,
    ) {}

    /**
     * @param  CarbonImmutable  $stoppedAt  when the lost system took its last request
     * @param  array{by: User, reason: string}|null  $confirmed  an admin who opens although not everything is known or gone
     *
     * @throws OutsideLogBroken nothing was done
     * @throws BackupRefused another replay is going on
     */
    public function run(CarbonImmutable $stoppedAt, ?array $confirmed): ReplayResult
    {
        $lost = $this->door->lost();
        $knownUntil = $this->knownUntil();
        $run = $this->book->begin(BackupBook::REPLAY, 'database');

        $people = $this->people($lost);
        $this->files($lost);
        $failed = $this->jobs();
        $this->signEverybodyOut();

        $result = new ReplayResult(count($lost), $people['again'], $people['held'], $people['failed'], $this->stillThere($lost), $failed,
            $knownUntil->lessThan($stoppedAt) ? $knownUntil : null, $stoppedAt);
        $opens = $result->isClean() || ($confirmed !== null && $result->mayBeConfirmed());
        DB::transaction(function () use ($run, $lost, $result, $opens, $confirmed): void {
            if ($opens) {
                $this->writeBack($lost);
            }
            $this->book->replayIsDone($run->id, $result->toArray() + ['confirmed_by' => $result->isClean() ? null : $confirmed['by']->id ?? null], $opens);
            $this->audit->audit('restore.replayed', $run, after: ['opens' => $opens], reason: $result->isClean() ? null : $confirmed['reason'] ?? null);
        });

        return $result->thatOpens($opens);
    }

    /** Until when no deletion can be missing: what is in this database, or outside, whichever knows more. */
    private function knownUntil(): CarbonImmutable
    {
        $here = DB::scalar('SELECT max(occurred_at) FROM audit_logs');
        $here = is_string($here) ? CarbonImmutable::parse($here) : CarbonImmutable::createFromTimestamp(0);

        return $here->max($this->outside->knowsUntil() ?? $here);
    }

    /**
     * @param  list<array<string, mixed>>  $lost
     * @return array{again: int, held: list<string>, failed: list<string>}
     */
    private function people(array $lost): array
    {
        $done = ['again' => 0, 'held' => [], 'failed' => []];
        foreach ($lost as $line) {
            if ($line['type'] !== 'persons' || $line['method'] !== 'tombstoned') {
                continue;
            }
            $id = (string) $line['record'];
            // Made and erased after the copy: there is nobody to erase.
            if (DB::table('persons')->where('id', $id)->whereNull('erased_at')->doesntExist()) {
                continue;
            }
            try {
                $this->erasure->eraseAgain($id) ? $done['again']++ : $done['held'][] = $id;
            } catch (Throwable $broken) {
                report($broken);
                $done['failed'][] = $id;
            }
        }

        return $done;
    }

    /** @param  list<array<string, mixed>>  $lost */
    private function files(array $lost): void
    {
        $ids = array_column(array_filter($lost, static fn (array $line): bool => $line['type'] === 'files' && $line['method'] === 'deleted'), 'record');
        foreach (array_chunk($ids, 500) as $some) {
            foreach (StoredFile::query()->whereIn('id', $some)->whereNull('deleted_at')->get() as $file) {
                rescue(fn () => $this->files->delete($file, 'restore'));
            }
        }
    }

    /**
     * The jobs of the night go by time, so they take the same rows again. Not the one that erases people: it would text them once more.
     *
     * @return list<string> what broke
     */
    private function jobs(): array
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
        foreach ($this->night->run() as $run) {
            if ($run->status === 'failed') {
                $broken[] = $run->rule;
            }
        }

        return $broken;
    }

    /**
     * @param  list<array<string, mixed>>  $lost
     * @return array<string, int> table => rows that were deleted and are here again
     */
    private function stillThere(array $lost): array
    {
        $ids = [];
        foreach ($lost as $line) {
            if ($line['method'] === 'deleted') {
                $ids[(string) $line['type']][] = (string) $line['record'];
            }
        }
        $tables = array_column(DB::select("SELECT c.table_name AS name FROM information_schema.columns c WHERE c.table_schema = 'public' AND c.column_name = 'id' AND c.data_type = 'uuid' AND c.table_name = ANY (?::text[])",
            [PgArray::literal(array_keys($ids))]), 'name');
        $left = [];
        foreach ($tables as $table) {
            $rows = DB::table($table)->whereRaw('id = ANY (?::uuid[])', [PgArray::literal($ids[$table])])
                ->when($table === 'files', fn ($query) => $query->whereNull('deleted_at'))->count();
            if ($rows > 0) {
                $left[$table] = $rows;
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
