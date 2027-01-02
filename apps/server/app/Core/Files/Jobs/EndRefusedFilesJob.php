<?php

declare(strict_types=1);

namespace App\Core\Files\Jobs;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\Scan\ScanState;
use App\Core\People\Contracts\HeldPeople;
use App\Core\Queues\QueueName;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/** The content of files that were refused or could not be checked goes after uploads.refused_keep_days; the row stays and still says so. Not of who is under a legal hold. */
final class EndRefusedFilesJob implements ShouldQueue
{
    use Queueable;

    private const int A_NIGHT = 1000;

    public int $tries = 3;

    /** @var list<int> seconds between the tries: a storage that is down needs a while */
    public array $backoff = [60, 900];

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance->value);
    }

    public function handle(FileStore $files, HeldPeople $held, SettingsService $settings, Clock $clock): void
    {
        $before = $clock->now()->utc()->subDays($settings->int('uploads.refused_keep_days'))->format('Y-m-d H:i:s.uP');
        $isFree = "NOT {$held->sql('files.owner_person_id', 'files.uploaded_by')}";
        $failed = null;
        foreach (StoredFile::query()->whereRaw(ScanState::STOPPED_SQL)->whereNull('deleted_at')->where('scanned_at', '<', $before)->whereRaw($isFree)
            ->orderBy('scanned_at')->orderBy('id')->limit(self::A_NIGHT)->get(['id', 'owner_person_id', 'uploaded_by']) as $row) {
            try {
                DB::transaction(function () use ($row, $held, $isFree, $files): void {
                    // A hold of this very second waits for these rows, or is seen here.
                    $held->lock($row->owner_person_id === null ? [] : [$row->owner_person_id], $row->uploaded_by === null ? [] : [$row->uploaded_by]);
                    $file = StoredFile::query()->whereKey($row->id)->whereNull('deleted_at')->whereRaw($isFree)->lockForUpdate()->first();
                    if ($file !== null) {
                        $files->delete($file, 'stopped by the scanner');
                    }
                }, 2);
            } catch (Throwable $why) {
                $failed = $why;
            }
        }
        if ($failed !== null) {
            throw $failed;
        }
    }
}
