<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** The answer of the doctor: words, an offered visit, or both; never nothing. */
final class ReportAnswerRequest extends FormRequest
{
    use ProblemValidation;

    public const int TEXT_MAX = 2000;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['offersVisit' => ['required', 'boolean'], 'text' => [...($this->boolean('offersVisit') ? ['nullable'] : ['required']), 'string', 'max:'.self::TEXT_MAX]];
    }

    public function text(): ?string
    {
        $text = trim($this->string('text')->toString());

        return $text === '' ? null : $text;
    }
}
