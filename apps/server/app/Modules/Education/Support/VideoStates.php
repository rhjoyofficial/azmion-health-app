<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Modules\Education\Models\HealthVideo;

/**
 * The states of a health video and the ways between them (plan-WP-23 "States of a video"). The database holds the same table and
 * is the wall (health_videos_guard); this class lets an Action refuse with words before the database does.
 *
 * It does not know everything the wall knows: a doctor's video that staff took off or sent back goes from `ready` to `published`
 * only through a person (decision 18). The Action that publishes asks that by itself.
 */
final class VideoStates
{
    public const array ALL = ['draft', 'processing', 'failed', 'ready', 'in_review', 'rejected', 'published', 'unpublished'];

    /** Not sent yet: they count for `videos.unfinished_per_person`. */
    public const array UNFINISHED = ['draft', 'processing', 'failed', 'ready'];

    private const array MOVES = [
        'doctor' => [
            'draft' => ['processing'],
            'processing' => ['ready', 'failed'],
            'failed' => ['processing', 'draft'],
            'ready' => ['in_review', 'published', 'draft'],
            'in_review' => ['published', 'rejected', 'ready'],
            'rejected' => ['ready', 'draft'],
            'published' => ['unpublished'],
            'unpublished' => ['ready', 'draft'],
        ],
        'company' => [
            'draft' => ['processing'],
            'processing' => ['published', 'failed'],
            'failed' => ['processing', 'draft'],
            'published' => ['unpublished'],
            'unpublished' => ['published', 'draft'],
        ],
    ];

    public static function mayMove(string $publisher, string $from, string $to): bool
    {
        return in_array($to, self::MOVES[$publisher][$from] ?? [], true);
    }

    /** @throws VideoProblem 409 `film_gone`; `video_state_changed`: somebody was faster, or the page is old */
    public static function assertMove(HealthVideo $video, string $to): void
    {
        self::assertFilmIsThere($video);
        if (! self::mayMove($video->publisher_type, $video->status, $to)) {
            throw VideoProblem::of('video_state_changed');
        }
    }

    /**
     * What somebody approves or patients watch does not move (decision 13). Every Action that changes title, text, topic, language,
     * cover, subtitles or film of a video asks this on the locked row, before anything else about the state.
     *
     * @throws VideoProblem 409 `film_gone`, `video_is_live` or `video_in_review`
     */
    public static function assertChangeable(HealthVideo $video): void
    {
        self::assertFilmIsThere($video);
        if ($video->status === 'in_review') {
            throw VideoProblem::of('video_in_review');
        }
        if ($video->status === 'published' && $video->publisher_type === 'doctor') {
            throw VideoProblem::of('video_is_live');
        }
    }

    /** A video whose film is gone stays where it is for good (decisions 26 and 31): another film is a new video. */
    private static function assertFilmIsThere(HealthVideo $video): void
    {
        if ($video->isFilmGone()) {
            throw VideoProblem::of('film_gone');
        }
    }
}
