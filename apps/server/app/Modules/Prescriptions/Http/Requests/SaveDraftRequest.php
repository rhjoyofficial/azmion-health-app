<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Prescriptions\Support\DraftInput;
use App\Modules\Prescriptions\Support\SafetyFacts;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The whole draft of the writing page (plan-WP-17 decisions 2 to 7). Types, lists and lengths are looked at here; what belongs together, in DoseFields and DraftLines. */
final class SaveDraftRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'version' => ['present', 'nullable', 'string', 'max:64'],
            'diagnosis' => ['nullable', 'string', 'max:500'],
            'adviceBn' => ['nullable', 'string', 'max:2000'],
            'adviceEn' => ['nullable', 'string', 'max:2000'],
            'followUpAfterDays' => ['nullable', 'integer', 'between:1,365'],

            // The draft of the AI that lines were taken from; without the key the old one stays.
            'aiDraftId' => ['sometimes', 'nullable', 'uuid'],

            'facts' => ['present', 'array'],
            'facts.allergies.answer' => ['nullable', Rule::in(SafetyFacts::ALLERGY_ANSWERS)],
            'facts.allergies.said' => ['nullable', 'array', 'max:20'],
            'facts.allergies.said.*' => ['string', 'max:120'],
            'facts.pregnancy' => ['nullable', Rule::in(SafetyFacts::PREGNANCY_ANSWERS)],
            'facts.weight.kg' => ['nullable', 'string', 'regex:/\A[1-9]\d{0,2}(\.\d)?\z/'],
            'facts.weight.not_known' => ['nullable', 'boolean'],
            'facts.weight.said_by' => ['nullable', 'string', 'max:80'],
            'facts.age_years' => ['nullable', 'integer', 'between:0,120'],

            ...DraftInput::lineRules(),
            ...DraftInput::testRules(),

            'answers' => ['present', 'array', 'max:100'],
            'answers.*.key' => ['required', 'string', 'max:200', 'distinct:strict'],
            'answers.*.text' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return DraftInput::names();
    }

    /** @return array<string, mixed> */
    public function draft(): array
    {
        /** @var array<string, mixed> $draft */
        $draft = $this->validated();
        $draft['lines'] = DraftInput::lines((array) $draft['lines']);
        $draft['followUpAfterDays'] = isset($draft['followUpAfterDays']) ? (int) $draft['followUpAfterDays'] : null;
        $draft['facts']['age_years'] = isset($draft['facts']['age_years']) ? (int) $draft['facts']['age_years'] : null;

        return $draft;
    }
}
