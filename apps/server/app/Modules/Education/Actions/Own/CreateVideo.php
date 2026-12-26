<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Own;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Support\UnfinishedVideos;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoRows;
use App\Modules\Education\Support\VideoSide;
use App\Modules\Education\Support\VideoTopics;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * A new video without a film (plan-WP-23 decision 12): of the doctor who is signed in, or of the company. The film comes after it,
 * so a text is not lost when an upload fails.
 */
final class CreateVideo
{
    public function __construct(
        private readonly VideoRows $rows,
        private readonly UnfinishedVideos $unfinished,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{title: string, description: string|null, topic_id: string, language: string, has_speech: bool}  $text
     *
     * @throws ModelNotFoundException 404: this login is no doctor who works here
     * @throws VideoProblem 403 `doctor_suspended`, 409 `too_many_unfinished`, 422 `topic_off`
     */
    public function handle(User $user, VideoSide $side, array $text): HealthVideo
    {
        return DB::transaction(function () use ($user, $side, $text): HealthVideo {
            $doctorId = $side === VideoSide::Doctor ? $this->rows->assertMayPublish($user) : null;
            $this->unfinished->assertRoom($user->id, $side);
            VideoTopics::assertActive($text['topic_id']);

            $video = HealthVideo::query()->create([
                ...$text,
                'publisher_type' => $doctorId === null ? 'company' : 'doctor',
                'doctor_id' => $doctorId,
                'uploaded_by' => $user->id,
                'status' => 'draft',
                'is_sample' => $user->is_sample,
            ]);
            $this->audit->audit('video.created', $video, [], $video->only(['publisher_type', 'language', 'has_speech', 'topic_id']));

            return $video;
        }, 2);
    }
}
