<?php

declare(strict_types=1);

namespace App\Core\DataRights\HealthRecord;

use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\Retention\DeletionLines;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\People\Contracts\HeldPeople;
use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * The content of the files of a health record that ended. The record names them in `files.ended_person_id`, so a file the storage does
 * not let go is found again: by the next try, and by every later night.
 */
final class DeleteEndedFilesJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 200;

    public int $tries = 3;

    /** @var list<int> seconds before the next try: a storage that is down needs a while */
    public array $backoff = [60, 900];

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(FileStore $files, NamedFiles $named, HeldPeople $held, HealthRecordYears $years, Clock $clock): void
    {
        $run = new ErasureRun('retention', HealthRecordYears::RULE, (string) $years->years(), (string) Str::uuid7($clock->now()));
        $failed = null;
        $after = null;
        do {
            $some = StoredFile::query()->whereNotNull('ended_person_id')->whereNull('deleted_at')
                ->whereRaw("NOT {$held->sql('files.ended_person_id', '(SELECT p.user_id FROM persons p WHERE p.id = files.ended_person_id)')}")
                ->when($after !== null, static fn ($rest) => $rest->whereRaw('(ended_person_id, id) > (?, ?)', $after))->orderBy('ended_person_id')->orderBy('id')->limit(self::AT_ONCE)->pluck('ended_person_id', 'id')->map(strval(...))->all();
            $last = array_key_last($some);
            $after = $last === null ? null : [$some[$last], $last];
            foreach (array_diff_key($some, array_flip($named->among(array_keys($some)))) as $id => $personId) {
                try {
                    DB::transaction(fn () => $this->delete($files, $named, $held, $id, $personId, $run, $clock), 2);
                } catch (Throwable $why) {
                    $failed = $why;
                }
            }
        } while ($after !== null);
        if ($failed !== null) {
            throw $failed;
        }
    }

    /**
     * A file cannot come back, so everything is asked once more: a hold waits for the row of the person (PlaceLegalHold), a new name for the
     * row of the file. Always the person first. Who is held or named by now keeps the file, and nothing is written.
     */
    private function delete(FileStore $files, NamedFiles $named, HeldPeople $held, string $id, string $personId, ErasureRun $run, Clock $clock): void
    {
        HealthRecordRule::lockPerson($personId);
        if (DB::table('persons')->where('id', $personId)->whereRaw($held->sql('persons.id', 'persons.user_id'))->exists()) {
            return;
        }
        $file = StoredFile::query()->whereKey($id)->where('ended_person_id', $personId)->lockForUpdate()->first();
        if ($file === null || $file->isDeleted() || $named->among([$id]) !== []) {
            return;
        }
        DeletionLines::write($run, 'files', [$id => $personId], $clock->now());
        // The object last: when the storage refuses, the row and its line roll back and the file is found again.
        $files->delete($file, HealthRecordYears::RULE);
    }
}
