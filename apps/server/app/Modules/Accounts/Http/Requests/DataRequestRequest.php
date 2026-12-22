<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Accounts\Support\DataRequests;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A data-rights request (plan-WP-08 decisions 29 and 32): the type, and for a correction what is wrong in the asker's
 * own words, 1 to 1,000 characters. The words of any other type are not kept.
 */
final class DataRequestRequest extends FormRequest
{
    use ProblemValidation {
        failedValidation as private failedValidationAsProblem;
    }

    /** On the website a refused form goes back with 303, as every other refusal of this page does (AccountsProblem). */
    protected function failedValidation(Validator $validator): void
    {
        if ($this->header('X-Inertia') !== null && ! $this->is('api/*')) {
            throw new ValidationException($validator, back(303)->withErrors($validator->errors(), $this->errorBag));
        }
        $this->failedValidationAsProblem($validator);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'type' => ['required', 'string', Rule::in(DataRequests::TYPES)],
            'details' => ['nullable', 'string', 'max:1000', Rule::requiredIf(fn (): bool => $this->input('type') === 'correction')],
        ];
    }

    /** @return 'export'|'correction'|'deletion' */
    public function type(): string
    {
        /** @var 'export'|'correction'|'deletion' $type */
        $type = (string) $this->input('type');

        return $type;
    }

    public function details(): ?string
    {
        $details = trim((string) $this->input('details'));

        return $details === '' ? null : $details;
    }
}
