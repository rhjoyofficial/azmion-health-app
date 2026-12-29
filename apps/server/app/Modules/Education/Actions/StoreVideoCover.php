<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions;

use App\Core\Files\Bucket;
use App\Core\Files\FileRefused;
use App\Core\Files\FileStore;
use App\Core\Files\ImageLimits;
use App\Core\Files\ImageReencoder;
use App\Core\Files\ImageVariants;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Settings\SettingsService;
use Illuminate\Support\Facades\DB;

/**
 * The cover of a health video (plan-WP-10 decision 24b): the picture drawn anew (nothing of the upload survives but its
 * pixels), and its small WebP copies, one per width of `site.image_widths`, none above `low_data.image_max_kb`. Only the
 * copies are ever sent, by GET /media/video-covers/{video}/{width}.
 *
 * It stores the files and nothing else (plan-WP-23 decision 10): the caller puts the id on the video, only while the video may be
 * changed, and hands the fileIds() of the old cover to VideoFiles::deleteAfterCommit().
 */
final class StoreVideoCover
{
    public function __construct(
        private readonly FileStore $files,
        private readonly ImageReencoder $reencoder,
        private readonly ImageVariants $variants,
        private readonly SettingsService $settings,
    ) {}

    /** @throws FileRefused the bytes are no JPEG or PNG picture that can be used */
    public function handle(string $videoId, string $bytes, string $createdBy): StoredFile
    {
        // Drawn before the transaction: it takes the longest and needs no row.
        $picture = $this->reencoder->reencode($bytes, new ImageLimits(downscale: true));
        $widths = array_map(intval(...), $this->settings->list('site.image_widths'));
        $copies = $this->variants->make($picture, $widths, $this->settings->int('low_data.image_max_kb') * 1024);

        return DB::transaction(function () use ($videoId, $picture, $copies, $createdBy): StoredFile {
            $cover = $this->files->storeGenerated(ObjectPath::healthVideoCover($videoId), $picture->bytes, $picture->mime, createdBy: $createdBy);
            foreach ($copies as $copy) {
                $this->files->storeGenerated(ObjectPath::healthVideoCoverVariant($cover->id, $copy->width), $copy->bytes, ImageVariants::MIME, createdBy: $createdBy);
            }

            return $cover;
        });
    }

    /** @return list<string> the cover as drawn and its live copies: what goes when the cover goes */
    public static function fileIds(string $coverFileId): array
    {
        return [$coverFileId, ...array_values(DB::table('files')->where('bucket', Bucket::PublicMedia->value)->whereNull('deleted_at')
            ->where('object_key', 'like', "video-cover-variants/{$coverFileId}/%")->pluck('id')->map(fn (mixed $id): string => (string) $id)->all())];
    }

    /** The stored copy of this width of a video's live cover, or null. Whether it may be seen is ReadPublicVideos' answer. */
    public static function copy(string $videoId, int $width): ?StoredFile
    {
        return StoredFile::query()
            ->where('bucket', Bucket::PublicMedia->value)
            ->whereNull('deleted_at')
            ->whereRaw(
                "object_key = (SELECT 'video-cover-variants/' || c.id || '/w' || ?::int
                    FROM health_videos v JOIN files c ON c.id = v.cover_file_id AND c.deleted_at IS NULL WHERE v.id = ?)",
                [$width, $videoId],
            )
            ->first();
    }
}
