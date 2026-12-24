<?php

declare(strict_types=1);

namespace App\Modules\Vault\Jobs;

use App\Core\Files\Bucket;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Modules\Vault\Support\FilesPointedAt;
use App\Modules\Vault\Support\MayDestroy;
use App\Modules\Vault\Support\PersonRow;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Deletes the pictures and PDFs of the vault that no row names: the server died between the file and its page (plan-WP-18
 * decision 9). Only files under the key of this module, older than a day, are looked at. Hourly the files of the last week;
 * once a week, with $full, all of them. A job looks at a limited number and queues the next one from where it stopped.
 */
final class SweepVaultFilesJob implements ShouldQueue
{
    use Queueable;

    private const int LOOKS = 2000;

    private const int DELETES = 300;

    /** @param  string|null  $afterId  the last file the job before this one looked at */
    public function __construct(public readonly ?string $afterId = null, public readonly bool $full = false)
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(Clock $clock, FilesPointedAt $references, PersonRow $people, MayDestroy $mayDestroy, FileStore $store): void
    {
        $files = $this->look($clock->now());
        $ids = array_values($files->map(fn (StoredFile $file): string => $file->id)->all());
        $named = array_flip($references->among($ids));
        $deleted = 0;
        foreach ($files as $file) {
            if (isset($named[$file->id])) {
                continue;
            }
            try {
                $deleted += $this->sweep($file, $references, $people, $mayDestroy, $store) ? 1 : 0;
            } catch (Throwable $failed) {
                report($failed);
            }
            if ($deleted >= self::DELETES) {
                self::dispatch($file->id, $this->full);

                return;
            }
        }
        if (count($ids) === self::LOOKS) {
            self::dispatch($ids[self::LOOKS - 1], $this->full);
        }
    }

    /**
     * The next files in the order of their ids, which is the order they were made in.
     *
     * @return Collection<int, StoredFile>
     */
    private function look(CarbonImmutable $now): Collection
    {
        $files = StoredFile::query()->whereNull('files.deleted_at')->where('files.bucket', Bucket::Vault->value)
            ->whereRaw("files.object_key LIKE 'persons/' || files.owner_person_id || '/pages/%'")
            ->where('files.id', '<', self::firstIdOf($now->subDay()))
            ->where('files.created_at', '<', $now->subDay()->format('Y-m-d H:i:s.uP'));
        if ($this->afterId !== null) {
            $files->where('files.id', '>', $this->afterId);
        } elseif (! $this->full) {
            $files->where('files.id', '>=', self::firstIdOf($now->subDays(7)));
        }

        return MayDestroy::onlyFree($files, 'files.owner_person_id')->orderBy('files.id')->limit(self::LOOKS)->get(['files.id', 'files.owner_person_id']);
    }

    private function sweep(StoredFile $file, FilesPointedAt $references, PersonRow $people, MayDestroy $mayDestroy, FileStore $store): bool
    {
        return DB::transaction(function () use ($file, $references, $people, $mayDestroy, $store): bool {
            $personId = (string) $file->owner_person_id;
            $people->lock($personId);
            if (! $mayDestroy->for($personId)) {
                return false;
            }
            // Whoever writes a foreign key to this file holds its row until they are done: wait for them, then ask again.
            $live = StoredFile::query()->whereKey($file->id)->whereNull('deleted_at')->lockForUpdate()->first();
            if ($live === null || $references->among([$live->id]) !== []) {
                return false;
            }
            $store->delete($live, 'no row names this vault file');

            return true;
        }, 2);
    }

    /** The smallest UUIDv7 of a moment: the walk then needs no index of its own. */
    private static function firstIdOf(CarbonImmutable $moment): string
    {
        $hex = str_pad(dechex((int) $moment->format('Uv')), 12, '0', STR_PAD_LEFT);

        return substr($hex, 0, 8).'-'.substr($hex, 8).'-0000-0000-000000000000';
    }
}
