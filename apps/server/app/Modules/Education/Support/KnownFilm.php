<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoStatement;
use Carbon\CarbonImmutable;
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

    private const string HERE = <<<'SQL'
        WITH promised AS (
            SELECT s.accepted_at, s.id, s.taken_off_at, f.sha256 = (SELECT sha256 FROM files WHERE id = mine.film) AS is_same, v.unpublished_at, mine.is_last_shown
            FROM (SELECT ?::uuid AS video, ?::uuid AS film, ?::boolean AS is_last_shown) mine
            JOIN health_videos v ON v.id = mine.video
            JOIN health_video_statements s ON s.video_id = v.id
            JOIN files f ON f.id = s.source_file_id
        )
        SELECT max(taken_off_at) FROM promised
        WHERE is_same AND NOT (is_last_shown AND coalesce(
            (SELECT last.is_same FROM promised last WHERE last.accepted_at <= last.unpublished_at ORDER BY last.accepted_at DESC, last.id DESC LIMIT 1), false))
        SQL;

    /**
     * Staff judged against these films of this video: written at the promise, once, where no later approval empties it. Every way of
     * taking a film off comes here, so that needsPerson() of SubmitVideo finds it.
     *
     * @param  array<array-key, string|null>  $filmIds
     */
    public static function remember(HealthVideo $video, array $filmIds, CarbonImmutable $at): void
    {
        HealthVideoStatement::query()->where('video_id', $video->id)->whereIn('source_file_id', array_values(array_unique(array_filter($filmIds))))
            ->whereNull('taken_off_at')->update(['taken_off_at' => $at]);
    }

    /**
     * The films that open reports are about. A video can be reported only while people can watch it, so it is the film that was promised
     * last before the report, also when the doctor has put another one in since.
     *
     * @return list<string>
     */
    public static function reported(HealthVideo $video): array
    {
        return array_values(array_filter(array_column(DB::select(<<<'SQL'
            SELECT DISTINCT (SELECT s.source_file_id FROM health_video_statements s
                              WHERE s.video_id = r.video_id AND s.accepted_at <= r.created_at ORDER BY s.accepted_at DESC, s.id DESC LIMIT 1) AS film
              FROM health_video_reports r WHERE r.video_id = ?::uuid AND r.status = 'open'
            SQL, [$video->id]), 'film')));
    }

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

    /**
     * What staff did with the very same film in other videos, the hardest first. The page of a company video and the approval show it,
     * and the audit of a publishing names the first one. It holds nobody up; the Action that publishes asks isClosedNow().
     *
     * @return list<array{what: string, video: HealthVideo}>
     */
    public static function stopped(HealthVideo $video): array
    {
        return array_map(fn (HealthVideo $other): array => ['what' => (string) $other->getAttribute('what'), 'video' => $other],
            array_values(array_filter(self::others($video), fn (HealthVideo $other): bool => $other->getAttribute('what') !== null)));
    }

    /**
     * When did staff take this very film off THIS video? The video forgets that when a person approves another film for it; the promise
     * keeps it. Null as well while the page shows the last taking off (`$isLastShown`) and that one was about the same film: one fact
     * is said once. Which film it was about: the one promised last before it.
     */
    public static function takenOffHere(HealthVideo $video, bool $isLastShown): ?CarbonImmutable
    {
        $at = $video->source_file_id === null ? null : DB::scalar(self::HERE, [$video->id, $video->source_file_id, $isLastShown]);

        return $at === null ? null : CarbonImmutable::parse($at);
    }

    /** @return list<string> the rounds of the approval that were about the film that is in the video now */
    public static function roundsOfFilm(HealthVideo $video): array
    {
        return $video->source_file_id === null ? [] : array_column(DB::select(<<<'SQL'
            SELECT r.id FROM health_video_reviews r JOIN files f ON f.id = r.source_file_id
            WHERE r.video_id = ?::uuid AND f.sha256 = (SELECT sha256 FROM files WHERE id = ?::uuid)
            SQL, [$video->id, $video->source_file_id]), 'id');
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
