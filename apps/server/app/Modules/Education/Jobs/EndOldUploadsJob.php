<?php

declare(strict_types=1);

namespace App\Modules\Education\Jobs;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Queues\QueueName;
use App\Modules\Education\Actions\Upload\UploadTime;
use App\Modules\Education\Support\FilmRoom;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Ends the uploads whose time is over and deletes the pieces nobody needs (plan-WP-23 decisions 1, 4 and 26); once an hour.
 *
 * A piece is found by its address in the store and not by its row: a worker that is killed between the store and the row leaves a file
 * without one, or whose upload is forgotten. The pieces of an upload that is open, or complete and waiting for the cutter, are never touched.
 */
final class EndOldUploadsJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 200;

    /** After so many failures one after the other the store is away: the next hour goes on. */
    private const int GIVE_UP_AFTER = 3;

    /** ObjectPath::healthVideoPiece() begins like this; BEHIND is the first address that sorts after all of them. */
    private const string FIRST = 'film-pieces/';

    private const string BEHIND = 'film-pieces0';

    public int $tries = 1;

    public int $timeout = 600;

    /** @param  string  $after  the last address of the portion before, so a file that cannot be deleted is not met again and again */
    public function __construct(private readonly string $after = self::FIRST)
    {
        $this->onQueue(QueueName::Media);
    }

    public function handle(UploadTime $time, FilmRoom $room, FileStore $files): void
    {
        // First: an upload that waited for room gets its time back before anybody looks at the end of it.
        if ($room->isAboveFloor()) {
            $time->goOn();
        }
        $time->endOld();
        $time->forgetOld();

        $portion = $this->portion();
        $failures = 0;
        foreach ($portion as $row) {
            try {
                $files->delete(StoredFile::query()->findOrFail($row->id), 'upload_ended');
                $failures = 0;
            } catch (Throwable $e) {
                report($e);
                if (++$failures === self::GIVE_UP_AFTER) {
                    return;
                }
            }
        }

        if (count($portion) === self::AT_ONCE) {
            self::dispatch($portion[self::AT_ONCE - 1]->object_key);
        }
    }

    /** @return list<object{id: string, object_key: string}&\stdClass> */
    private function portion(): array
    {
        /** @var list<object{id: string, object_key: string}&\stdClass> $rows */
        $rows = DB::select(<<<'SQL'
            SELECT f.id, f.object_key
              FROM files f LEFT JOIN health_video_uploads u ON u.id::text = split_part(f.object_key, '/', 2)
             WHERE f.bucket = 'staging' AND f.deleted_at IS NULL
               AND f.object_key COLLATE "C" > ? AND f.object_key COLLATE "C" < ?
               AND (u.id IS NULL OR u.status IN ('ended', 'used'))
             ORDER BY f.object_key COLLATE "C"
             LIMIT ?
            SQL, [$this->after, self::BEHIND, self::AT_ONCE]);

        return $rows;
    }
}
