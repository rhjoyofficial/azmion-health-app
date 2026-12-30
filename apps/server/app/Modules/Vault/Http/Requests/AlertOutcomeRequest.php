<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Ui\Words;
use App\Modules\Vault\Support\AlertOutcome;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** What a doctor did about an alert, with a note (plan-WP-18 decision 34). Which outcomes need the note is asked by the Action. */
final class AlertOutcomeRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['outcome' => ['bail', 'required', Rule::enum(AlertOutcome::class)], 'note' => ['bail', 'nullable', 'string', 'max:1000']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['outcome.*' => Words::get('vault_alerts.form.choose'), 'note.*' => Words::get('vault_alerts.form.note_long', ['max' => 1000])];
    }

    public function outcome(): AlertOutcome
    {
        return AlertOutcome::from($this->string('outcome')->toString());
    }

    public function note(): ?string
    {
        return $this->filled('note') ? $this->string('note')->toString() : null;
    }
}
