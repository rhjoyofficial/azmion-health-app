<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** One allergy (plan-WP-08 decision 9): substance 1 to 100, an optional generic name, the reaction in own words, severity. */
final class AllergyRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'substance' => ['required', 'string', 'min:1', 'max:100'],
            'generic_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'reaction' => ['sometimes', 'nullable', 'string', 'max:500'],
            'severity' => ['required', 'string', 'in:mild,moderate,severe,unknown'],
        ];
    }

    /** @return array{substance: string, substance_generic: string|null, reaction_enc: string|null, severity: string} */
    public function row(): array
    {
        return [
            'substance' => trim((string) $this->input('substance')),
            'substance_generic' => $this->text('generic_name'),
            'reaction_enc' => $this->text('reaction'),
            'severity' => (string) $this->input('severity'),
        ];
    }

    private function text(string $key): ?string
    {
        $value = trim((string) $this->input($key));

        return $value === '' ? null : $value;
    }
}
