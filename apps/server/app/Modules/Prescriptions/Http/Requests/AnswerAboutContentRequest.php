<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** POST /admin/content-questions/{question}/answer: yes or no, with a reason. */
final class AnswerAboutContentRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['answer' => ['required', 'in:yes,no'], 'reason' => ReasonRequest::rule()];
    }
}
