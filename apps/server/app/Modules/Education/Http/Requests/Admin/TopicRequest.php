<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Requests\Admin;

use App\Core\Ui\Words;
use App\Modules\Education\Http\Requests\TextRules;
use App\Modules\Education\Http\Requests\VideoRequest;

/** The names and the place of a topic: { name_bn, name_en, sort } with { key } for a new one and { is_active, version } for a change. */
final class TopicRequest extends VideoRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name_bn' => ['required', ...TextRules::line(1, 120)],
            'name_en' => ['required', ...TextRules::line(1, 120)],
            'sort' => ['required', 'integer', 'min:0', 'max:32767'],
            ...($this->route('topic') === null
                // The word in the public address. `sample_` marks the topics that sample:reset removes.
                ? ['key' => ['required', 'string', 'regex:/\A[a-z][a-z0-9_]{1,63}\z/', 'doesnt_start_with:sample_', 'unique:health_video_topics,key']]
                : ['is_active' => ['required', 'boolean']]),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'key.regex' => Words::get('admin_videos.topic.key_error'),
            'key.doesnt_start_with' => Words::get('admin_videos.topic.key_sample'),
            'key.unique' => Words::get('admin_videos.topic.key_taken'),
        ];
    }

    /** @return array{name_bn: string, name_en: string, sort: int} */
    public function values(): array
    {
        return ['name_bn' => (string) $this->text('name_bn'), 'name_en' => (string) $this->text('name_en'), 'sort' => (int) $this->validated('sort')];
    }
}
