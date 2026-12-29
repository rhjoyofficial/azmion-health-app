<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Files\FileRefused;
use App\Core\Files\FileStore;
use App\Core\Files\ImageLimits;
use App\Core\Files\ImageReencoder;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Ui\Words;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A CMS picture (plan-WP-09 decision 44 as rebuilt on 18 Dec 2026): PNG or JPEG, sniffed from the bytes. The base's
 * ImageReencoder reads the structure by its own rules and writes a new picture of the pixels only: the orientation is
 * applied, EXIF, GPS and every other text are gone, the type out is the type in, and a long side above 4096 px is made
 * 4096 (a PNG with one see-through colour loses it when made smaller, and is accepted). Only that picture is stored, in
 * public-media under cms/images/{fileId}, with its width and height; it is public at /media/{fileId} at once (LiveCmsImage). The size cap
 * `uploads.max_original_mb` is the Form Request's (it never reaches here). One audit row.
 * With it go the small copies of the picture (CmsImageCopies, plan-WP-10 decision 31): drawn before the transaction,
 * stored in it, so a picture and its copies are there together or not at all.
 */
final class UploadCmsImage
{
    /** FileRefused reason => the words the editor shows. */
    private const array WORDS = [
        'image_too_large' => 'admin_errors.image_too_large',
        'image_unreadable' => 'admin_errors.image_unreadable',
    ];

    public function __construct(
        private readonly ImageReencoder $reencoder,
        private readonly FileStore $files,
        private readonly AuditLogger $audit,
        private readonly CmsImageCopies $copies,
    ) {}

    /** @throws ValidationException on `file`, with the words of the refusal */
    public function handle(string $bytes, string $userId): StoredFile
    {
        try {
            $picture = $this->reencoder->reencode($bytes, new ImageLimits(downscale: true));
        } catch (FileRefused $refused) {
            throw ValidationException::withMessages(['file' => [Words::get(self::WORDS[$refused->reason] ?? 'admin_cms.image.refused')]]);
        }

        $copies = $this->copies->draw($picture);

        return DB::transaction(function () use ($picture, $copies, $userId): StoredFile {
            $file = $this->files->storeGenerated(
                ObjectPath::cmsImage(), $picture->bytes, $picture->mime, createdBy: $userId, widthPx: $picture->width, heightPx: $picture->height,
            );
            $this->audit->audit('cms.image_uploaded', $file, [], [
                'mime' => $file->mime, 'width' => $picture->width, 'height' => $picture->height, 'size_bytes' => (int) $file->size_bytes,
            ]);
            $this->copies->store($file->id, $copies, $userId);

            return $file;
        });
    }
}
