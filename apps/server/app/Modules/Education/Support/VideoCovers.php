<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Files\Bucket;
use App\Modules\Education\Models\HealthVideo;
use Illuminate\Support\Facades\DB;

/** The addresses of the covers of a page of videos, all in one read: of each the smallest copy there is. */
final class VideoCovers
{
    /**
     * @param  list<HealthVideo>  $videos  only those whose cover the reader may see
     * @return array<string, string> by video id; a video without a cover is not in it
     */
    public static function addresses(VideoSide $side, array $videos): array
    {
        $covers = array_filter(array_column(array_map(fn (HealthVideo $video): array => ['id' => $video->id, 'cover' => $video->cover_file_id], $videos), 'cover', 'id'));
        if ($covers === []) {
            return [];
        }

        // The keys of the copies are read as the index has them, one range for each cover (as ReadPublicVideos does).
        $widths = array_column(DB::select(
            <<<'SQL'
                SELECT c.id AS cover_id, min(substr(split_part(k.object_key, '/', 3), 2)::int) AS width
                FROM unnest(?::uuid[]) c (id)
                CROSS JOIN LATERAL (SELECT f.object_key, f.size_bytes FROM files f WHERE f.bucket = ? AND f.deleted_at IS NULL
                    AND f.object_key COLLATE "C" >= 'video-cover-variants/' || c.id || '/w'
                    AND f.object_key COLLATE "C" < 'video-cover-variants/' || c.id || '/x' OFFSET 0) k
                GROUP BY c.id
                SQL,
            ['{'.implode(',', array_unique($covers)).'}', Bucket::PublicMedia->value],
        ), 'width', 'cover_id');

        $addresses = [];
        foreach ($covers as $videoId => $coverId) {
            if (isset($widths[$coverId])) {
                $addresses[$videoId] = $side->cover($videoId, (int) $widths[$coverId], $coverId);
            }
        }

        return $addresses;
    }
}
