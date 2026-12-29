<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Http\ProblemDetails;
use App\Core\Ui\Words;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A CMS write refused by the state of what it names. A picture (plan-WP-09 decision 44): a publish whose version names a picture that
 * is no longer a live original (422 image_deleted, on `versionId`), or the delete of a picture a published or scheduled
 * version shows (409 image_in_use, on `file`). Or by the state of a blog topic (plan-WP-10 decision 22a): a post that
 * takes a topic deleted meanwhile (422 topic_gone, on `topics`), or the delete of a topic a post uses (409 topic_in_use,
 * on `topic`). Or by a schedule (review R4 of WP-10): a legal text called final while another version waits for its time
 * (409 schedule_waiting, on `set`). JSON callers get the problem with its code and the field's words; an Inertia form
 * goes back to its page with the words on the field.
 */
final class CmsRefused extends RuntimeException implements ShouldntReport
{
    private function __construct(
        public readonly int $status,
        public readonly string $problem,
        public readonly string $field,
        public readonly string $words,
    ) {
        parent::__construct($problem);
    }

    public static function imageDeleted(): self
    {
        return new self(422, 'image_deleted', 'versionId', 'admin_cms.error.image_deleted');
    }

    public static function imageInUse(): self
    {
        return new self(409, 'image_in_use', 'file', 'admin_cms.error.image_in_use');
    }

    public static function topicGone(): self
    {
        return new self(422, 'topic_gone', 'topics', 'admin_cms.error.topic_gone');
    }

    public static function topicInUse(): self
    {
        return new self(409, 'topic_in_use', 'topic', 'admin_cms.error.topic_in_use');
    }

    public static function scheduleWaiting(): self
    {
        return new self(409, 'schedule_waiting', 'set', 'admin_cms.error.schedule_waiting');
    }

    public function render(Request $request): Response
    {
        $words = Words::get($this->words);
        if ($request->hasHeader('X-Inertia')) {
            return back(303)->withErrors([$this->field => $words]);
        }

        return ProblemDetails::response($request, $this->status, $this->problem, $words, extensions: ['errors' => [$this->field => [$words]]]);
    }
}
