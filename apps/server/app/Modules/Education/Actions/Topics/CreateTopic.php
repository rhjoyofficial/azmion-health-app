<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Topics;

use App\Core\Audit\AuditLogger;
use App\Core\Ui\Words;
use App\Modules\Education\Models\HealthVideoTopic;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A new topic (plan-WP-23 "Routes", topics). It can be chosen at once, and its key is the word in a public address for good. */
final class CreateTopic
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{key: string, name_bn: string, name_en: string, sort: int}  $values
     *
     * @throws ValidationException 422: the key is taken, also by somebody who was faster
     */
    public function handle(array $values): HealthVideoTopic
    {
        try {
            return DB::transaction(function () use ($values): HealthVideoTopic {
                $topic = HealthVideoTopic::query()->create([...$values, 'is_active' => true]);
                $this->audit->audit('video_topic.created', $topic, [], [...$values, 'is_active' => true]);

                return $topic;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['key' => Words::get('admin_videos.topic.key_taken')]);
        }
    }
}
