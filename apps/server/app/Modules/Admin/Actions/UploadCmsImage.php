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
 * public-media under cms/images/{fileId}; it is public at /media/{fileId} at once (LiveCmsImage). The size cap
 * `uploads.max_original_mb` is the Form Request's (it never reaches here). One audit row.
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
    ) {}

    /** @throws ValidationException on `file`, with the words of the refusal */
    public function handle(string $bytes, string $userId): StoredFile
    {
        try {
            $picture = $this->reencoder->reencode($bytes, new ImageLimits(downscale: true));
        } catch (FileRefused $refused) {
            throw ValidationException::withMessages(['file' => [Words::get(self::WORDS[$refused->reason] ?? 'admin_cms.image.refused')]]);
        }

        return DB::transaction(function () use ($picture, $userId): StoredFile {
            $file = $this->files->storeGenerated(ObjectPath::cmsImage(), $picture->bytes, $picture->mime, createdBy: $userId);
            $this->audit->audit('cms.image_uploaded', $file, [], [
                'mime' => $file->mime, 'width' => $picture->width, 'height' => $picture->height, 'size_bytes' => (int) $file->size_bytes,
            ]);

            return $file;
        });
    }
}
