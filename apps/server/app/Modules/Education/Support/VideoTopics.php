<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Modules\Education\Models\HealthVideoTopic;

/** The topics somebody may choose from: the active ones, and the one the video has already. */
final class VideoTopics
{
    /** @return list<array{id: string, name: array{bn: string, en: string}}> */
    public static function choices(?string $presentId = null): array
    {
        return array_values(HealthVideoTopic::query()
            ->where(fn ($query) => $query->where('is_active', true)->when($presentId !== null, fn ($q) => $q->orWhere('id', $presentId)))
            ->orderBy('sort')->orderBy('key')->get()
            ->map(fn (HealthVideoTopic $topic): array => ['id' => $topic->id, 'name' => self::name($topic)])->all());
    }

    /** @throws VideoProblem 422 `topic_off` */
    public static function assertActive(string $id): void
    {
        if (! HealthVideoTopic::query()->whereKey($id)->where('is_active', true)->exists()) {
            throw VideoProblem::of('topic_off', 'topic_id');
        }
    }

    /** @return array{bn: string, en: string} */
    public static function name(HealthVideoTopic $topic): array
    {
        return ['bn' => $topic->name_bn, 'en' => $topic->name_en];
    }
}
