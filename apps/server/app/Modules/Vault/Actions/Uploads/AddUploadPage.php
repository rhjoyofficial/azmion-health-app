<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Uploads;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItemPage;
use App\Modules\Vault\Support\FilesPointedAt;
use App\Modules\Vault\Support\OneUploadAtATime;
use App\Modules\Vault\Support\PersonRow;
use App\Modules\Vault\Support\StoredPage;
use App\Modules\Vault\Support\UploadDoor;
use App\Modules\Vault\Support\UploadRefused;
use App\Modules\Vault\Support\UploadStatus;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Takes in one page of an open upload (plan-WP-18 decision 9). A page that is there already is the answer to a second try, so a
 * phone on a weak link may send it again. "Is it open" comes first: a finished upload answers alike, whatever became of its paper.
 *
 * The picture is stored first and named by its page row in a short transaction after it: inside one transaction a rollback
 * would forget the file and leave its bytes in the bucket. When the page cannot be written, the file just stored goes again.
 */
final class AddUploadPage
{
    public function __construct(
        private readonly OneUploadAtATime $oneAtATime,
        private readonly StoreUploadPage $store,
        private readonly UploadDoor $door,
        private readonly PersonRow $people,
        private readonly LockUpload $uploads,
        private readonly FilesPointedAt $references,
        private readonly FileStore $files,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  string|null  $orderId  the order of a lab, or null: the side of the person
     *
     * @throws UploadRefused
     */
    public function handle(User $actor, string $personId, string $uploadId, int $pageNo, UploadedFile $picture, ?string $orderId = null): void
    {
        $this->door->authorize($actor, $personId, $orderId);
        $this->oneAtATime->run($actor->id, function () use ($actor, $personId, $uploadId, $pageNo, $picture, $orderId): void {
            $upload = UploadSession::query()->where('person_id', $personId)->where('user_id', $actor->id)->where('service_order_id', $orderId)->findOrFail($uploadId);
            $this->mustBeOpen($upload);
            if (self::hasPage($upload, $pageNo)) {
                return;
            }
            $page = $this->store->handle($upload, $pageNo, $picture);
            try {
                $written = DB::transaction(fn (): bool => $this->write($actor, $personId, $uploadId, $pageNo, $page, $orderId), 2);
            } catch (Throwable $failed) {
                $this->forget($uploadId, $page->file);
                throw $failed;
            }
            if (! $written) {
                $this->forget($uploadId, $page->file);
            }
        });
    }

    /** Under the locks: the right, the upload and the place may all have changed while the picture was drawn. False: the place was taken. */
    private function write(User $actor, string $personId, string $uploadId, int $pageNo, StoredPage $page, ?string $orderId): bool
    {
        $this->people->lock($personId);
        $this->door->authorize($actor, $personId, $orderId);
        $upload = $this->uploads->handle($actor, $personId, $uploadId, $orderId);
        $this->mustBeOpen($upload);
        if (self::hasPage($upload, $pageNo)) {
            return false;
        }

        VaultItemPage::query()->create([
            'upload_session_id' => $upload->id, 'page_no' => $pageNo, 'file_id' => $page->file->id, 'width_px' => $page->widthPx, 'height_px' => $page->heightPx,
        ]);
        $upload->forceFill(['status' => UploadStatus::Reduced->value, 'reduced_file_id' => $upload->reduced_file_id ?? $page->file->id])->save();

        return true;
    }

    private static function hasPage(UploadSession $upload, int $pageNo): bool
    {
        return $upload->pages()->where('page_no', $pageNo)->exists();
    }

    private function mustBeOpen(UploadSession $upload): void
    {
        if (! UploadStatus::from($upload->status)->isOpen() || $upload->expires_at->lessThanOrEqualTo($this->clock->now())) {
            throw UploadRefused::because('upload_closed');
        }
    }

    /**
     * Deletes the file just stored, unless a row names it: when the answer of the commit was lost, the page may be there. So the
     * rows are asked under the lock of the upload, which waits for a commit still on its way. What fails here is found by the sweep.
     */
    private function forget(string $uploadId, StoredFile $file): void
    {
        try {
            $isNamed = DB::transaction(function () use ($uploadId, $file): bool {
                UploadSession::query()->whereKey($uploadId)->lockForUpdate()->first(['id']);

                return $this->references->among([$file->id]) !== [];
            });
            if (! $isNamed) {
                $this->files->delete($file, 'vault page not kept');
            }
        } catch (Throwable $failed) {
            report($failed);
        }
    }
}
