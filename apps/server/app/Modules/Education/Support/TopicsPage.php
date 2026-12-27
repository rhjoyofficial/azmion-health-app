<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Http\ETag;
use App\Core\Http\PublicUrl;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoTopic;

/** The props of the page of the topics (types/admin-videos.d.ts: VideoTopicsPageProps). */
final class TopicsPage
{
    public const string PATH = '/admin/videos/topics';

    /** @return array<string, mixed> */
    public static function props(): array
    {
        // What a doctor has not sent is not counted: the number would tell its topic (plan-WP-23 decision 32).
        $videos = HealthVideo::query()->openToStaff()->groupBy('topic_id')->toBase()->selectRaw('topic_id, count(*) AS videos')->pluck('videos', 'topic_id');

        return [
            'topics' => array_values(HealthVideoTopic::query()->orderBy('sort')->orderBy('key')->get()->map(fn (HealthVideoTopic $topic): array => [
                'key' => $topic->key,
                'name' => VideoTopics::name($topic),
                'sort' => $topic->sort,
                'isActive' => $topic->is_active,
                'videos' => (int) ($videos[$topic->id] ?? 0),
                'version' => ETag::forModel($topic),
                'save' => PublicUrl::to(self::PATH."/{$topic->id}"),
            ])->all()),
            'actions' => ['create' => PublicUrl::to(self::PATH), 'back' => VideoSide::Company->list()],
        ];
    }
}
