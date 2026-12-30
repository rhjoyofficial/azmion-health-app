<?php

declare(strict_types=1);

namespace App\Modules\Vault\Jobs;

use App\Core\Database\Casts\PgArray;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\FilesPointedAt;
use App\Modules\Vault\Support\ItemTombstone;
use App\Modules\Vault\Support\MayDestroy;
use App\Modules\Vault\Support\PersonRow;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * First the values somebody took back (decision 26): their rows go, for as long as nothing stands against it.
 *
 * Hourly (plan-WP-18 decision 19): the title and the files of a deleted upload go together, the oldest papers first. What must
 * wait (a legal hold, a switched-off account, a prescription that rests on the paper, a consult it belongs to) is left out of the
 * query itself, so it never fills a run. A file that another record names stays with that record.
 *
 * One transaction for each paper: when the storage fails on one file the whole paper stays, and the next run repairs it,
 * because deleting an object that is gone is no error.
 */
final class PurgeDeletedVaultFilesJob implements ShouldQueue
{
    use Queueable;

    private const int FILES_A_RUN = 300;

    private const string RULE = 'vault.item.deleted';

    private const int VALUES_A_RUN = 500;

    private const string VALUE_RULE = 'vault.value.deleted';

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(Clock $clock, PersonRow $people, MayDestroy $mayDestroy, FilesPointedAt $references, FileStore $store): void
    {
        $run = (string) Str::uuid7();
        $this->values($clock, $people, $mayDestroy, $run);
        // A reference nobody knows stops the run here; inside the loop it would pass for one broken paper.
        $references->compare();
        $due = MayDestroy::onlyFree(self::due(), 'vault_items.person_id')->orderBy('vault_items.deleted_at')->orderBy('vault_items.id')
            ->limit(self::FILES_A_RUN)->get(['vault_items.id', 'vault_items.person_id']);
        $deleted = 0;
        foreach ($due as $item) {
            if ($deleted >= self::FILES_A_RUN) {
                return;
            }
            try {
                $deleted += DB::transaction(function () use ($item, $clock, $people, $mayDestroy, $references, $store, $run): int {
                    $people->lock($item->person_id);

                    return $mayDestroy->for($item->person_id) ? $this->purge($item->id, $run, $clock, $references, $store) : 0;
                }, 2);
            } catch (Throwable $failed) {
                report($failed);
            }
        }
    }

    /** A value a doctor was shown is never deleted (DeleteObservation refuses it), and is left alone here all the same. */
    private function values(Clock $clock, PersonRow $people, MayDestroy $mayDestroy, string $run): void
    {
        $due = MayDestroy::onlyFree(Observation::query(), 'observations.person_id')->whereNotNull('observations.deleted_at')->whereNull('observations.folded_into_alert_id')
            ->whereDoesntHave('criticalAlert')->orderBy('observations.deleted_at')->orderBy('observations.id')->limit(self::VALUES_A_RUN)->get(['observations.id', 'observations.person_id']);
        foreach ($due->groupBy('person_id') as $personId => $values) {
            try {
                DB::transaction(function () use ($personId, $values, $clock, $people, $mayDestroy, $run): void {
                    $people->lock((string) $personId);
                    if (! $mayDestroy->for((string) $personId)) {
                        return;
                    }
                    /** @var list<object{id: string}> $gone */
                    $gone = DB::select('DELETE FROM observations WHERE id = ANY (?::uuid[]) AND deleted_at IS NOT NULL RETURNING id', [PgArray::literal(array_values($values->pluck('id')->all()))]);
                    DB::table('deletion_logs')->insert(array_map(fn (object $value): array => [
                        'data_type' => 'observations', 'record_id' => $value->id, 'person_id' => $personId, 'method' => 'deleted', 'trigger' => 'data_rights',
                        'rule_key' => self::VALUE_RULE, 'rule_value' => $value->id, 'files_deleted' => 0, 'job_run_id' => $run, 'deleted_at' => $clock->now()->format('Y-m-d H:i:s.uP'),
                    ], $gone));
                }, 2);
            } catch (Throwable $failed) {
                report($failed);
            }
        }
    }

    /** @return Builder<VaultItem> */
    private static function due(): Builder
    {
        return ItemTombstone::free(VaultItem::query())->where('vault_items.status', 'deleted');
    }

    /** @return int how many files were deleted */
    private function purge(string $itemId, string $run, Clock $clock, FilesPointedAt $references, FileStore $store): int
    {
        DB::update('UPDATE vault_items SET updated_at = updated_at WHERE id = ?', [$itemId]);
        $item = self::due()->find($itemId);
        if ($item === null) {
            return 0;
        }
        $pages = $item->pages()->pluck('file_id', 'id');
        $fileIds = array_values(array_unique(array_filter([...$pages->values()->all(), $item->file_id, $item->original_file_id], is_string(...))));
        $kept = $references->among($fileIds, except: [
            'vault_items' => [$item->id],
            'vault_item_pages' => array_values(array_map(strval(...), $pages->keys()->all())),
            'upload_sessions' => array_values(UploadSession::query()->where('vault_item_id', $item->id)->pluck('id')->all()),
        ]);
        // One that is deleted already was logged by whoever deleted it.
        $files = StoredFile::query()->whereIn('id', array_diff($fileIds, $kept))->whereNull('deleted_at')->orderBy('id')->get();

        $at = $clock->now();
        ItemTombstone::finish($item, $at);
        DB::table('deletion_logs')->insert($files->map(fn (StoredFile $file): array => [
            'data_type' => 'files', 'record_id' => $file->id, 'person_id' => $item->person_id, 'method' => 'deleted', 'trigger' => 'data_rights',
            'rule_key' => self::RULE, 'rule_value' => $item->id, 'files_deleted' => 1, 'job_run_id' => $run, 'deleted_at' => $at->format('Y-m-d H:i:s.uP'),
        ])->all());
        // Last: the bytes do not come back with a rollback.
        foreach ($files as $file) {
            $store->delete($file, 'vault item deleted');
        }

        return $files->count();
    }
}
