<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Services\Actions\Partner\AnswerOrder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Why the partner says no: one of the fixed words. */
final class DeclineRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reason' => ['bail', 'required', 'string', Rule::in(AnswerOrder::REASONS)]];
    }

    /** @return value-of<AnswerOrder::REASONS> */
    public function reason(): string
    {
        return AnswerOrder::REASONS[(int) array_search($this->input('reason'), AnswerOrder::REASONS, true)];
    }
}
