<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Own;

use App\Core\Audit\AuditLogger;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Education\Support\ChangeableVideo;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoSide;
use App\Modules\Education\Support\VideoStates;
use App\Modules\Education\Support\VideoTopics;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Title, text, topic, language and "somebody speaks". A doctor's video that was sent back or taken off is open again with it, also
 * when nothing was changed: `ready`, to be sent once more (plan-WP-23 decision 12). Who took it off stays on the row, so that a
 * person looks at it again (decision 18).
 */
final class SaveVideoText
{
    public function __construct(private readonly ChangeableVideo $videos, private readonly AuditLogger $audit) {}

    /**
     * @param  array{title: string, description: string|null, topic_id: string, language: string, has_speech: bool}  $text
     *
     * @throws ModelNotFoundException 404
     * @throws VideoProblem
     * @throws StaleWrite 409 or 412
     */
    public function handle(User $user, VideoSide $side, string $videoId, array $text, ?string $version): void
    {
        DB::transaction(function () use ($user, $side, $videoId, $text, $version): void {
            $video = $this->videos->lock($user, $side, $videoId, $version);
            if ($text['topic_id'] !== $video->topic_id) {
                VideoTopics::assertActive($text['topic_id']);
            }

            $video->fill($text);
            if ($side === VideoSide::Doctor && in_array($video->status, ['rejected', 'unpublished'], true)) {
                VideoStates::assertMove($video, 'ready');
                $video->fill(['status' => 'ready', 'reviewed_at' => null, 'reviewed_by' => null, 'review_note' => null]);
            }
            // The website shows no film with speech and without subtitles (decision 24), and the database holds it.
            if ($video->is_public && $video->has_speech && $video->caption_file_id === null) {
                $video->is_public = false;
            }

            $changed = array_keys($video->getDirty());
            if ($changed === []) {
                return;
            }
            $before = array_intersect_key($video->getOriginal(), array_flip($changed));
            $video->save();
            $this->audit->audit('video.text_changed', $video, $before, $video->only($changed));
        }, 2);
    }
}
