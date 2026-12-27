<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Ui\Words;
use App\Modules\Education\Models\HealthVideoTopic;
use Illuminate\Validation\ValidationException;

/**
 * Each name of a topic stands once, in both languages, without looking at case and spaces. The two unique indexes of
 * health_video_topics are the wall, also for two people at one moment; this class says afterwards which name it was.
 */
final class TopicNames
{
    /** As the indexes compare (migration 023000). */
    private const string SAME = "lower(regexp_replace(normalize(%s, NFC), '\\s', '', 'g'))";

    /**
     * After a refusal of the database, outside its transaction: every field that has a taken name. None of them: it was the key.
     *
     * @param  array{name_bn: string, name_en: string, ...}  $values
     */
    public static function refusal(array $values, ?string $topicId = null): ValidationException
    {
        $taken = array_filter(['name_bn', 'name_en'], fn (string $field): bool => HealthVideoTopic::query()
            ->when($topicId !== null, fn ($query) => $query->whereKeyNot($topicId))
            ->whereRaw(sprintf(self::SAME, $field).' = '.sprintf(self::SAME, '?::text'), [$values[$field]])->exists());

        return ValidationException::withMessages($taken === []
            ? ['key' => Words::get('admin_videos.topic.key_taken')]
            : array_fill_keys($taken, Words::get('admin_videos.topic.name_taken')));
    }
}
