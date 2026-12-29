<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use App\Core\Http\ProblemValidation;

/** Which end, and why (plan-WP-17 decision 24). `signed` is no choice here: only the signature writes it. */
final class CloseConsultRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'kind' => ['required', Rule::in(['no_prescription', 'unable_to_complete'])],
            'reason' => ReasonRequest::rule(),
        ];
    }

    /** @return 'no_prescription'|'unable_to_complete' */
    public function kind(): string
    {
        return $this->input('kind') === 'unable_to_complete' ? 'unable_to_complete' : 'no_prescription';
    }

    public function reason(): string
    {
        return trim($this->string('reason')->toString());
    }
}
