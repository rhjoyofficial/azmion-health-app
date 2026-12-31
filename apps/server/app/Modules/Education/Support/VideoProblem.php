<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Http\ProblemDetails;
use App\Core\Ui\Words;
use App\Modules\Education\Models\HealthVideo;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Request;
use LogicException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A refusal of an Action of the health videos. The codes and their status are fixed here, the words stand in
 * `videos_common.problem.<code>`. Thrown before anything is written, or inside the transaction so that nothing of it is kept.
 *
 * JSON callers get the problem with its code (a 422 names the field too); an Inertia form goes back with the words on the field.
 * $facts are extra members of the JSON answer: numbers, never a file name or a note. A title only in otherFilmRunning(): it goes to
 * the person who sends that film and nowhere else, for no answer and no refusal is written into a log.
 */
final class VideoProblem extends RuntimeException implements ShouldntReport
{
    /** code => HTTP status */
    public const array CODES = [
        // The upload (plan-WP-23 decisions 1 to 4).
        'video_too_large' => 413,
        'not_a_film' => 422,
        'kind_not_taken' => 422,
        'upload_running' => 409,
        'too_many_unfinished' => 409,
        'monthly_limit' => 409,
        'storage_low' => 503,
        'upload_ended' => 409,
        'upload_stopped' => 409,
        'more_has_arrived' => 409,
        'upload_of_somebody_else' => 409,
        'other_film' => 409,
        'piece_unknown' => 422,
        'piece_wrong_size' => 422,
        'piece_wrong_code' => 422,
        'pieces_missing' => 409,
        // A change of the video (decisions 13, 16, 24 and 26).
        'video_is_live' => 409,
        'video_in_review' => 409,
        'video_state_changed' => 409,
        'video_was_sent' => 409,
        'video_was_published' => 409,
        'film_gone' => 409,
        'topic_off' => 422,
        'promises_missing' => 422,
        'wording_changed' => 409,
        'picture_unreadable' => 422,
        'captions_unreadable' => 422,
        'captions_too_large' => 413,
        'doctor_suspended' => 403,
        // The decision of staff (decisions 7, 14 and 15).
        'own_video' => 403,
        'already_decided' => 409,
        'checks_missing' => 422,
        'note_missing' => 422,
        'nothing_to_try' => 409,
        // For the staff only: the doctor of such a film reads the words of FailCode::FilmClosed (decision 18).
        'film_closed' => 409,
        // Watching (decision 23) and the switch for the website (decision 24).
        'already_reported' => 409,
        'website_not_allowed' => 422,
        'captions_missing' => 422,
    ];

    /** @param  array<string, mixed>  $facts */
    private function __construct(
        public readonly string $problem,
        public readonly int $status,
        public readonly string $field,
        public readonly array $facts,
        private readonly string $wordKey,
        /** @var array<string, string> what stands in the words: a limit of the settings */
        private readonly array $values = [],
    ) {
        parent::__construct($problem);
    }

    /** @param  array<string, mixed>  $facts */
    public static function of(string $code, string $field = 'form', array $facts = []): self
    {
        $status = self::CODES[$code] ?? throw new LogicException("VideoProblem has no code {$code}: add it with its words");

        return new self($code, $status, $field, $facts, $code);
    }

    /** One film at a time: which video it belongs to, and the way there. */
    public static function otherFilmRunning(HealthVideo $other): self
    {
        $side = $other->doctor_id === null ? VideoSide::Company : VideoSide::Doctor;

        return self::of('upload_running', facts: ['running' => ['title' => $other->title, 'href' => $side->to($other->id)]]);
    }

    /** No new film is taken; what was typed is saved. */
    public static function storageLow(): self
    {
        return self::of('storage_low');
    }

    /** The same code for a film that is on its way: the page keeps it and tries again by itself. */
    public static function storageLowWaits(): self
    {
        return new self('storage_low', self::CODES['storage_low'], 'form', [], 'storage_low_waits');
    }

    public static function tooLarge(int $maxMb): self
    {
        return new self('video_too_large', self::CODES['video_too_large'], 'size_bytes', [], 'video_too_large', ['mb' => number_format($maxMb)]);
    }

    /** The same code for the company: its videos are never "sent", they are finished when their film is ready. */
    public static function tooManyUnfinished(VideoSide $side): self
    {
        return new self('too_many_unfinished', self::CODES['too_many_unfinished'], 'form', [],
            $side === VideoSide::Company ? 'too_many_unfinished_company' : 'too_many_unfinished');
    }

    public function words(): string
    {
        return Words::get("videos_common.problem.{$this->wordKey}", $this->values);
    }

    public function render(Request $request): Response
    {
        if ($request->hasHeader('X-Inertia')) {
            // The words only: what was typed is not sent back into the session.
            return redirect()->back(303)->withErrors([$this->field => $this->words()]);
        }

        return ProblemDetails::response($request, $this->status, $this->problem, $this->words(),
            extensions: [...$this->facts, ...($this->status === 422 ? ['errors' => [$this->field => [$this->words()]]] : [])]);
    }
}
