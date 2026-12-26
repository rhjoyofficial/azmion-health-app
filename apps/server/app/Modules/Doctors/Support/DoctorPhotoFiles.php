<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Files\Bucket;
use App\Core\Files\FileRefused;
use App\Core\Files\FileStore;
use App\Core\Files\ImageLimits;
use App\Core\Files\ImageReencoder;
use App\Core\Files\ImageVariants;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A doctor's photo and its small copy (plan-WP-11 decision 18): kept together and removed together. Both are drawn by the
 * server; nothing a sender uploaded is stored. Public only while the doctor is listed (the route of group C decides).
 *
 * The copy is its own `files` row. No column joins the two, so the copy carries the id of its photo as its name: it is
 * found among the pictures of the same uploader (an indexed column) in one query.
 */
final class DoctorPhotoFiles
{
    public const int MIN_SIDE = 256;

    public const int MAX_SIDE = 1024;

    public const int SMALL_WIDTH = 256;

    public function __construct(
        private readonly ImageReencoder $reencoder,
        private readonly ImageVariants $variants,
        private readonly FileStore $files,
    ) {}

    /**
     * Stores the photo and its copy. Call it before the transaction, and remove() when that one fails.
     *
     * @throws DoctorProblem 422, the picture is refused
     */
    public function store(string $doctorId, string $bytes, string $userId): StoredFile
    {
        try {
            $picture = $this->reencoder->reencode($bytes, new ImageLimits(minSide: self::MIN_SIDE, maxSide: self::MAX_SIDE, downscale: true, onWhite: true));
        } catch (FileRefused $refused) {
            throw UploadRefusal::of($refused, $bytes, 'photo');
        }

        $photo = $this->files->storeGenerated(ObjectPath::doctorPhoto($doctorId), $picture->bytes, $picture->mime, createdBy: $userId);
        try {
            foreach ($this->variants->make($picture, [self::SMALL_WIDTH]) as $copy) {
                $this->files->storeGenerated(ObjectPath::doctorPhoto($doctorId), $copy->bytes, ImageVariants::MIME, name: $photo->id, createdBy: $userId);
            }
        } catch (Throwable $e) {
            $this->remove($photo);

            throw $e;
        }

        return $photo;
    }

    /** The small copy; null for a photo that has none (then the photo itself is small enough or could not be copied). */
    public function smallOf(StoredFile $photo): ?StoredFile
    {
        if ($photo->uploaded_by === null) {
            return null;
        }

        return StoredFile::query()->where('uploaded_by', $photo->uploaded_by)->where('bucket', Bucket::PublicMedia->value)
            ->where('mime', ImageVariants::MIME)->whereNull('deleted_at')->orderByDesc('created_at')->get()
            ->first(fn (StoredFile $file): bool => $this->files->originalName($file) === $photo->id);
    }

    /** Both files. A photo that is gone already is no error. */
    public function remove(StoredFile $photo, string $reason = 'photo replaced'): void
    {
        $small = $this->smallOf($photo);
        $this->files->delete($photo, $reason);
        if ($small !== null) {
            $this->files->delete($small, $reason);
        }
    }

    /** Removes the photo with this id once the change that dropped it is committed. */
    public function removeAfterCommit(?string $photoFileId): void
    {
        if ($photoFileId === null) {
            return;
        }
        DB::afterCommit(function () use ($photoFileId): void {
            $photo = StoredFile::query()->find($photoFileId);
            if ($photo === null) {
                return;
            }
            try {
                $this->remove($photo);
            } catch (Throwable $e) {
                // The new photo stands; the old one is no longer reachable by any page. Somebody must clean up.
                report($e);
            }
        });
    }
}
