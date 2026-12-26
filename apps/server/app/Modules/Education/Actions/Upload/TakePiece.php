<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Upload;

use App\Core\Database\Casts\Bytea;
use App\Core\Files\FileStore;
use App\Core\Files\FilmType;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Education\Models\HealthVideoUpload;
use App\Modules\Education\Support\FilmRoom;
use App\Modules\Education\Support\VideoProblem;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * One piece of a film (plan-WP-23 decisions 1, 2 and 4). The bytes go to the store first and the row is written after that, so no lock
 * is held while a slow store works. Whoever finds at the writing that the piece is there already, or that the upload has ended,
 * deletes the own file again; what a killed worker left behind, EndOldUploadsJob finds by its address.
 *
 * Only the person the upload belongs to sends pieces: a company film is published as soon as it is ready, and its promises name that
 * person. The words may have changed since: that person promised what was valid at the opening, and the row says which words.
 */
final class TakePiece
{
    /** FilmType reads no further. */
    private const int HEAD_BYTES = 512;

    public function __construct(
        private readonly UploadDoor $door,
        private readonly UploadTime $time,
        private readonly FilmRoom $room,
        private readonly FileStore $files,
        private readonly Clock $clock,
    ) {}

    /** How long this piece must be: all but the last have piece_bytes, the last one is the rest. */
    public static function sizeOf(HealthVideoUpload $upload, int $number): int
    {
        return $number < $upload->pieces ? $upload->piece_bytes : $upload->size_bytes - ($upload->pieces - 1) * $upload->piece_bytes;
    }

    /**
     * @param  string  $ability  UploadDoor::DOCTOR or UploadDoor::STAFF
     * @param  string  $sha256  as the browser sent it
     * @param  resource  $body
     * @param  int|null  $filmBytes  the size of the film this piece is cut from; null: the page did not say it
     *
     * @throws ModelNotFoundException 404
     * @throws VideoProblem
     */
    public function handle(User $user, string $videoId, string $ability, int $number, string $sha256, mixed $body, ?int $filmBytes = null): void
    {
        $upload = $this->openUpload($this->door->video($user, $videoId, $ability)->id, $user);
        // Another tab threw that film away and began this one.
        if ($filmBytes !== null && $filmBytes !== $upload->size_bytes) {
            throw VideoProblem::of('upload_stopped');
        }
        if ($number < 1 || $number > $upload->pieces) {
            throw VideoProblem::of('piece_unknown', 'number');
        }
        $sha256 = strtolower($sha256);
        if (preg_match('/\A[0-9a-f]{64}\z/', $sha256) !== 1) {
            throw VideoProblem::of('piece_wrong_code', 'sha256');
        }
        // Before the room is asked: what is there needs no more of it.
        if ($this->isThere($upload, $number, $sha256)) {
            return;
        }
        $this->assertRoom($upload);

        $bytes = $this->read($upload, $number, $sha256, $body);
        if ($number === 1) {
            $this->assertFilm($upload, $bytes);
        }

        $file = $this->files->storeGenerated(ObjectPath::healthVideoPiece($upload->id, $number), $bytes, 'application/octet-stream', createdBy: $user->id);
        $isKept = false;
        try {
            $isKept = DB::transaction(fn (): bool => $this->keep($upload, $number, $sha256, $file), 2);
        } finally {
            if (! $isKept) {
                // A store that fails here must not hide why the piece was not kept; the clean-up comes by once more.
                rescue(fn () => $this->files->delete($file, 'piece_not_kept'));
            }
        }
    }

    /** @throws VideoProblem 409 `upload_ended`; `upload_stopped`; `upload_of_somebody_else`; `video_state_changed`: the film is whole already */
    private function openUpload(string $videoId, User $user): HealthVideoUpload
    {
        $upload = HealthVideoUpload::query()->where('video_id', $videoId)->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($upload !== null && in_array($upload->status, ['complete', 'used'], true)) {
            throw VideoProblem::of('video_state_changed');
        }

        if ($upload === null || $upload->status !== 'open' || $this->time->isOver($upload)) {
            throw VideoProblem::of($this->time->whyClosed($upload));
        }

        return $upload->user_id === $user->id ? $upload : throw VideoProblem::of('upload_of_somebody_else');
    }

    /** @throws VideoProblem 409 `other_film`: this number arrived with other bytes */
    private function isThere(HealthVideoUpload $upload, int $number, string $sha256): bool
    {
        $there = Bytea::bytes(DB::table('health_video_upload_pieces')->where('upload_id', $upload->id)->where('number', $number)->value('sha256'));

        return match (true) {
            $there === null => false,
            bin2hex($there) === $sha256 => true,
            default => throw VideoProblem::of('other_film'),
        };
    }

    /** @throws VideoProblem 503 `storage_low`: the film waits, and the page tries again by itself */
    private function assertRoom(HealthVideoUpload $upload): void
    {
        if (! $this->room->isAboveFloor()) {
            $this->time->wait($upload);
            throw VideoProblem::storageLowWaits();
        }
        if ($upload->waiting_since !== null) {
            $this->time->goOn($upload);
        }
    }

    /**
     * Never more than one byte beyond the size this piece must have.
     *
     * @param  resource  $body
     */
    private function read(HealthVideoUpload $upload, int $number, string $sha256, mixed $body): string
    {
        $size = self::sizeOf($upload, $number);
        $bytes = (string) stream_get_contents($body, $size + 1);
        if (strlen($bytes) !== $size) {
            throw VideoProblem::of('piece_wrong_size', 'number');
        }
        if (hash('sha256', $bytes) !== $sha256) {
            throw VideoProblem::of('piece_wrong_code', 'sha256');
        }

        return $bytes;
    }

    /**
     * A file that is no film ends its upload at once, so that the right one can be chosen. While nothing has arrived the upload goes
     * altogether and does not count for the month.
     */
    private function assertFilm(HealthVideoUpload $upload, string $bytes): void
    {
        $type = FilmType::sniff(substr($bytes, 0, self::HEAD_BYTES));
        if ($type === FilmType::Film) {
            return;
        }
        DB::transaction(function () use ($upload): void {
            $isOpen = HealthVideoUpload::query()->whereKey($upload->id)->where('status', 'open')->where('user_id', $upload->user_id)
                ->update(['status' => 'ended', 'waiting_since' => null]) === 1;
            if ($isOpen && ! $upload->arrived()->exists()) {
                HealthVideoUpload::query()->whereKey($upload->id)->delete();
            }
        }, 2);

        throw VideoProblem::of($type === FilmType::OldPhone ? 'kind_not_taken' : 'not_a_film', 'number');
    }

    /** @return bool whether the row holds this file; false: the same piece came a moment earlier */
    private function keep(HealthVideoUpload $upload, int $number, string $sha256, StoredFile $file): bool
    {
        // Held: two equal pieces, the clean-up and "it is whole" come one after the other from here on.
        if (DB::update("UPDATE health_video_uploads SET updated_at = updated_at WHERE id = ? AND status = 'open' AND user_id = ?", [$upload->id, $upload->user_id]) === 0) {
            $now = HealthVideoUpload::query()->find($upload->id);
            throw VideoProblem::of($now?->status === 'open' ? 'upload_of_somebody_else' : $this->time->whyClosed($now));
        }
        if ($this->isThere($upload, $number, $sha256)) {
            return false;
        }

        return DB::table('health_video_upload_pieces')->insert([
            'upload_id' => $upload->id, 'number' => $number, 'file_id' => $file->id, 'size_bytes' => $file->size_bytes,
            'sha256' => Bytea::literal((string) hex2bin($sha256)), 'created_at' => $this->clock->now()->format('Y-m-d H:i:s.uP'),
        ]);
    }
}
