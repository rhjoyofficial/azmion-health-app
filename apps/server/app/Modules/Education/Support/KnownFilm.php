<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Modules\Education\Models\HealthVideo;
use Illuminate\Support\Facades\DB;

/**
 * Was this very film (the same SHA-256) sent back or taken off by staff before, under whatever title and by whomever (plan-WP-23
 * decisions 18 and 34)? Asked when a video is sent, and shown to the reviewer. It is never told to a doctor.
 *
 * A video that has another film now is found through its promise, which names the film it was given for. The video forgets that it was
 * taken off when a person approves another film for it; the promise keeps it (taken_off_at).
 */
final class KnownFilm
{
    private const string SQL = <<<'SQL'
        SELECT EXISTS (
            SELECT 1 FROM files mine JOIN files same ON same.sha256 = mine.sha256
            WHERE mine.id = ?::uuid AND (
                EXISTS (SELECT 1 FROM health_video_reviews r WHERE r.source_file_id = same.id AND r.decision = 'sent_back')
                OR EXISTS (SELECT 1 FROM health_video_statements s WHERE s.source_file_id = same.id AND s.taken_off_at IS NOT NULL)
                OR EXISTS (
                    SELECT 1 FROM health_videos v
                    WHERE v.id IN (SELECT s.video_id FROM health_video_statements s WHERE s.source_file_id = same.id
                                   UNION ALL SELECT o.id FROM health_videos o WHERE o.source_file_id = same.id)
                      AND (v.person_shown_at IS NOT NULL
                           OR (v.unpublished_at IS NOT NULL AND (v.publisher_type = 'company' OR v.unpublished_by IS DISTINCT FROM v.uploaded_by)))
                )
            )
        )
        SQL;

    public static function is(HealthVideo $video): bool
    {
        return $video->source_file_id !== null && DB::scalar(self::SQL, [$video->source_file_id]) === true;
    }
}
