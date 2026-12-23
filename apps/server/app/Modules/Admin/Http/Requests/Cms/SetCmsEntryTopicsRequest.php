<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\Cms;

use App\Core\Http\ProblemValidation;
use App\Core\Ui\Words;
use App\Modules\Admin\Actions\SaveCmsTopic;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /admin/cms/entries/{entry}/topics (plan-WP-10 decision 22a): { topics: a list of topic ids in the editor's order,
 * empty to take them all off, version: the row version of the entry the page showed }. The number allowed on one post is
 * a setting, and whether each topic is still there is the database's answer: both in SetCmsEntryTopics. The ceiling here
 * only keeps a made-up body small.
 */
final class SetCmsEntryTopicsRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'topics' => ['present', 'array', 'list', 'max:'.SaveCmsTopic::MAX_TOPICS],
            'topics.*' => ['bail', 'required', 'string', 'uuid', 'distinct:ignore_case'],
            'version' => ['nullable', 'string', 'max:200'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $words = Words::get('admin_cms.topics.list_error');

        return [
            'topics.present' => $words, 'topics.array' => $words, 'topics.list' => $words, 'topics.max' => $words,
            'topics.*.required' => $words, 'topics.*.string' => $words, 'topics.*.uuid' => $words, 'topics.*.distinct' => $words,
        ];
    }

    /** @return list<string> lower-case ids, in the order sent */
    public function topicIds(): array
    {
        return array_map(fn (mixed $id): string => strtolower((string) $id), array_values((array) $this->validated('topics')));
    }

    public function version(): ?string
    {
        $version = $this->validated('version');

        return is_string($version) ? $version : null;
    }
}
