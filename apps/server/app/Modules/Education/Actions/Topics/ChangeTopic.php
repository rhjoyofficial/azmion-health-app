<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Topics;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Modules\Education\Models\HealthVideoTopic;
use App\Modules\Education\Support\TopicNames;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Names, place and switch of a topic. Never its key, and it is never deleted: videos stand under it. */
final class ChangeTopic
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{name_bn: string, name_en: string, sort: int, is_active: bool}  $values
     *
     * @throws ModelNotFoundException 404
     * @throws StaleWrite 409 or 412
     * @throws ValidationException 422: another topic has one of the names
     */
    public function handle(string $topicId, array $values, ?string $version): void
    {
        try {
            DB::transaction(function () use ($topicId, $values, $version): void {
                HealthVideoTopic::query()->findOrFail($topicId);
                ETag::check('health_video_topics', $topicId, $version);
                $topic = HealthVideoTopic::query()->findOrFail($topicId)->fill($values);
                $changed = array_keys($topic->getDirty());
                if ($changed === []) {
                    return;
                }

                $before = array_intersect_key($topic->getOriginal(), array_flip($changed));
                $topic->save();
                $this->audit->audit('video_topic.changed', $topic, $before, $topic->only($changed));
            }, 2);
        } catch (UniqueConstraintViolationException) {
            throw TopicNames::refusal($values, $topicId);
        }
    }
}
