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
 *
 * A film with the mark "a person is shown" is closed: it is never published again, under any title and by nobody. The database is the
 * wall (health_video_film_is_closed()); whoever publishes asks isClosedNow() first, to say why.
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

    /** More than one film ever gets; the hardest come first. */
    private const int MOST = 200;

    /** The videos with this film, now or before. What staff did counts for the film it was done to, not for one that came later. */
    private const string OTHERS = <<<'SQL'
        WITH same AS (SELECT f.id FROM files mine JOIN files f ON f.sha256 = mine.sha256 WHERE mine.id = ?::uuid),
        others AS (
            SELECT v.*, v.source_file_id IN (SELECT id FROM same) AS has_it_now,
                   EXISTS (SELECT 1 FROM health_video_statements s WHERE s.video_id = v.id AND s.source_file_id IN (SELECT id FROM same) AND s.taken_off_at IS NOT NULL) AS was_taken_off,
                   EXISTS (SELECT 1 FROM health_video_reviews r WHERE r.video_id = v.id AND r.source_file_id IN (SELECT id FROM same) AND r.decision = 'sent_back') AS was_sent_back
            FROM health_videos v
            WHERE v.id <> ?::uuid AND v.id IN (
                SELECT o.id FROM health_videos o WHERE o.source_file_id IN (SELECT id FROM same)
                UNION SELECT s.video_id FROM health_video_statements s WHERE s.source_file_id IN (SELECT id FROM same))
        )
        SELECT * FROM (
            SELECT others.*, has_it_now AND status = 'published' AS is_live,
                   CASE WHEN has_it_now AND person_shown_at IS NOT NULL THEN 'person_shown'
                        WHEN was_taken_off OR (has_it_now AND unpublished_at IS NOT NULL AND (publisher_type = 'company' OR unpublished_by IS DISTINCT FROM uploaded_by)) THEN 'taken_off'
                        WHEN was_sent_back THEN 'sent_back' END AS what
            FROM others) judged
        WHERE what IS NOT NULL OR is_live
        ORDER BY array_position(ARRAY['person_shown','taken_off','sent_back'], what) NULLS LAST, id LIMIT ?
        SQL;

    public static function is(HealthVideo $video): bool
    {
        return $video->source_file_id !== null && DB::scalar(self::SQL, [$video->source_file_id]) === true;
    }

    /**
     * Is this film closed? Ask it inside the transaction that publishes: it waits for a mark that is on its way, and a mark that
     * comes later waits for us.
     */
    public static function isClosedNow(HealthVideo $video): bool
    {
        return $video->source_file_id !== null && DB::scalar('SELECT health_video_film_is_closed(?::uuid, ?::uuid)', [$video->id, $video->source_file_id]) === true;
    }

    /** The same question for a page: it holds nobody up. */
    public static function isClosed(HealthVideo $video): bool
    {
        return in_array('person_shown', array_column(self::stopped($video), 'what'), true);
    }

    /**
     * What staff did with the very same film in other videos, the hardest first. The page of a company video shows it, and the audit
     * of its publishing names the first one.
     *
     * @return list<array{what: string, video: HealthVideo}>
     */
    public static function stopped(HealthVideo $video): array
    {
        return array_map(fn (HealthVideo $other): array => ['what' => (string) $other->getAttribute('what'), 'video' => $other],
            array_values(array_filter(self::others($video), fn (HealthVideo $other): bool => $other->getAttribute('what') !== null)));
    }

    /** @return array{}|array{known_film: string, known_film_video_id: string} for the audit row of a publishing */
    public static function forAudit(HealthVideo $video): array
    {
        $first = self::stopped($video)[0] ?? null;

        return $first === null ? [] : ['known_film' => $first['what'], 'known_film_video_id' => $first['video']->id];
    }

    /**
     * The other videos with this film that people can watch at this moment.
     *
     * @return list<HealthVideo>
     */
    public static function stillLive(HealthVideo $video): array
    {
        return array_values(array_filter(self::others($video), fn (HealthVideo $other): bool => $other->getAttribute('is_live') === true));
    }

    /** @return list<HealthVideo> with `what` and `is_live` beside its columns */
    private static function others(HealthVideo $video): array
    {
        return $video->source_file_id === null ? []
            : array_values(HealthVideo::fromQuery(self::OTHERS, [$video->source_file_id, $video->id, self::MOST])->all());
    }
}
