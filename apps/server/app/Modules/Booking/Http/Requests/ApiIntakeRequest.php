<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** The form of the app: a list of answers, each question once. SaveIntake holds every answer to its question. */
final class ApiIntakeRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'answers' => ['bail', 'present', 'array', 'list', 'max:50'],
            'answers.*' => ['bail', 'array:question,answer'],
            'answers.*.question' => ['bail', 'required', 'string', 'max:64', 'distinct:strict'],
            'answers.*.answer' => ['bail', 'present', 'nullable', 'string', 'max:8000'],
        ];
    }

    /** @return array<string, string> by the id of the question */
    public function answers(): array
    {
        $answers = [];
        /** @var array{question: string, answer: string|null} $one */
        foreach ((array) $this->validated('answers') as $one) {
            $answers[$one['question']] = $one['answer'] ?? '';
        }

        return $answers;
    }
}
