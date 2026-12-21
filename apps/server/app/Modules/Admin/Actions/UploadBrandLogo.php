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
 * The AD-38 logo upload (plan-WP-09 decision 25 as rebuilt on 18 Dec 2026): PNG only, each side 128 to 2048 px read
 * from the header before any decoding, never scaled. ImageReencoder sniffs the signature, reads the structure by its
 * own rules and writes a new PNG of the pixels only (no text, metadata or trailing data survives); only that picture is
 * stored, in public-media under brand/{fileId}. The file is not public until a brand save names it (decision 28).
 * The 1 MB cap is the Form Request's (it never reaches here).
 */
final class UploadBrandLogo
{
    public const int MIN_SIDE = 128;

    public const int MAX_SIDE = 2048;

    /** FileRefused reason => the words the form shows. */
    private const array WORDS = [
        'image_too_small' => 'admin_brand.logo.too_small',
        'image_too_large' => 'admin_brand.logo.too_large',
        'image_unreadable' => 'admin_errors.image_unreadable',
    ];

    public function __construct(
        private readonly ImageReencoder $reencoder,
        private readonly FileStore $files,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{file: StoredFile, bytes: string} the stored row and the re-encoded picture it holds
     *
     * @throws ValidationException on `file`, with the words of the refusal
     */
    public function handle(string $bytes, string $userId): array
    {
        try {
            $picture = $this->reencoder->reencode($bytes, new ImageLimits(['image/png'], self::MIN_SIDE, self::MAX_SIDE));
        } catch (FileRefused $refused) {
            throw ValidationException::withMessages(['file' => [Words::get(self::WORDS[$refused->reason] ?? 'admin_brand.logo.refused')]]);
        }

        $file = DB::transaction(function () use ($picture, $userId): StoredFile {
            $file = $this->files->storeGenerated(ObjectPath::brand(), $picture->bytes, 'image/png', createdBy: $userId);
            $this->audit->audit('brand.logo_uploaded', $file, [], [
                'mime' => $file->mime, 'width' => $picture->width, 'height' => $picture->height, 'size_bytes' => (int) $file->size_bytes,
            ]);

            return $file;
        });

        return ['file' => $file, 'bytes' => $picture->bytes];
    }
}
