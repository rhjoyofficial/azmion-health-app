<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Ui\Words;

/**
 * Why a film did not become a video (plan-WP-23 decision 7, "The end of a run, exactly"). The same list stands in two CHECKs
 * (health_videos.fail_code, health_video_runs.fail_code). A word of the cutter is never stored: it is matched to a case here.
 */
enum FailCode: string
{
    /** The cutter refused the film. */
    case NotAFilm = 'not_a_film';
    case WrongKind = 'wrong_kind';
    case TooLong = 'too_long';
    case TooShort = 'too_short';
    case Damaged = 'damaged';

    /** More picture points or tracks than we take. */
    case TooHeavy = 'too_heavy';

    /** The cutter stopped by itself. The same film would do it again. */
    case TimeUp = 'time_up';
    case ResultTooBig = 'result_too_big';
    case MemoryUp = 'memory_up';

    /** PHP looked at a finished version and did not believe it. */
    case ResultRefused = 'result_refused';

    /** Lost three times: the server, not the film. */
    case CutterLost = 'cutter_lost';

    /** Staff pressed "Give up". */
    case GivenUp = 'given_up';

    /** Staff marked this very film: a person is shown who may not be shown (decision 18). It is never published again. */
    case FilmClosed = 'film_closed';

    /** @param  array{minutes?: string}  $limits what a film may be: the words name what was broken */
    public function words(array $limits = []): string
    {
        return Words::get("videos_common.fail.{$this->value}", $limits);
    }

    /**
     * Staff also read when it was the server or can have been, and that a film is closed. A doctor reads no reason for the last: it
     * can be the film of somebody else (decision 34).
     *
     * @param  array{minutes?: string}  $limits
     */
    public function wordsForStaff(array $limits = []): string
    {
        return in_array($this, [self::MemoryUp, self::CutterLost, self::FilmClosed], true) ? Words::get("videos_common.fail_staff.{$this->value}") : $this->words($limits);
    }
}
