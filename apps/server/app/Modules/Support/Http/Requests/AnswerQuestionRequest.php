<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The one answer of a doctor to a question of ours (plan-WP-15 decision 29). */
final class AnswerQuestionRequest extends FormRequest
{
    /** @return array<string, list<string|int>> */
    public function rules(): array
    {
        return ['answer' => ['required', 'string', 'max:'.WriteToSupportRequest::MOST_LETTERS]];
    }

    public function answer(): string
    {
        return trim((string) $this->validated('answer'));
    }
}
