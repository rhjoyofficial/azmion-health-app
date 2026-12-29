<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Requests;

use App\Modules\Prescriptions\Enums\DoseUnit;
use App\Modules\Prescriptions\Enums\ScheduleKind;
use App\Modules\Prescriptions\Support\SafetyFacts;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use App\Core\Http\ProblemValidation;

/** The whole draft of the writing page (plan-WP-17 decisions 2 to 7). Types, lists and lengths are looked at here; what belongs together, in DoseFields and DraftLines. */
final class SaveDraftRequest extends FormRequest
{
    use ProblemValidation;

    public const int MAX_LINES = 30;

    private const array ROUTES = ['oral', 'topical', 'inhaled', 'injection', 'eye', 'ear', 'nasal', 'rectal', 'other'];

    private const array FOOD = ['before_food', 'after_food', 'with_food', 'bedtime'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $amount = ['nullable', 'string', 'regex:/\A\d{1,4}(\.\d)?\z/'];

        return [
            'version' => ['present', 'nullable', 'string', 'max:64'],
            'diagnosis' => ['nullable', 'string', 'max:500'],
            'adviceBn' => ['nullable', 'string', 'max:2000'],
            'adviceEn' => ['nullable', 'string', 'max:2000'],
            'followUpAfterDays' => ['nullable', 'integer', 'between:1,365'],

            'facts' => ['present', 'array'],
            'facts.allergies.answer' => ['nullable', Rule::in(SafetyFacts::ALLERGY_ANSWERS)],
            'facts.allergies.said' => ['nullable', 'array', 'max:20'],
            'facts.allergies.said.*' => ['string', 'max:120'],
            'facts.pregnancy' => ['nullable', Rule::in(SafetyFacts::PREGNANCY_ANSWERS)],
            'facts.weight.kg' => ['nullable', 'string', 'regex:/\A[1-9]\d{0,2}(\.\d)?\z/'],
            'facts.weight.not_known' => ['nullable', 'boolean'],
            'facts.weight.said_by' => ['nullable', 'string', 'max:80'],
            'facts.age_years' => ['nullable', 'integer', 'between:0,120'],

            'lines' => ['present', 'array', 'max:'.self::MAX_LINES],
            'lines.*.key' => ['required', 'string', 'max:64', 'distinct:strict'],
            'lines.*.medicineId' => ['present', 'nullable', 'uuid'],
            'lines.*.name' => ['nullable', 'string', 'max:120'],
            'lines.*.strength' => ['nullable', 'string', 'max:60'],
            'lines.*.contentIds' => ['nullable', 'array', 'max:12'],
            'lines.*.contentIds.*' => ['uuid'],
            'lines.*.route' => ['required', Rule::in(self::ROUTES)],
            'lines.*.kind' => ['required', Rule::enum(ScheduleKind::class)],
            'lines.*.unit' => ['required', Rule::enum(DoseUnit::class)],
            'lines.*.morning' => $amount, 'lines.*.noon' => $amount, 'lines.*.night' => $amount, 'lines.*.amount' => $amount, 'lines.*.maxPerDay' => $amount,
            'lines.*.everyHours' => ['nullable', 'integer', 'between:1,72'],
            'lines.*.stepDays' => ['nullable', 'integer', 'between:2,90'],
            'lines.*.weekDays' => ['nullable', 'array', 'max:7'],
            'lines.*.weekDays.*' => ['integer', 'between:1,7'],
            'lines.*.monthDay' => ['nullable', 'integer', 'between:1,28'],
            'lines.*.food' => ['nullable', Rule::in(self::FOOD)],
            'lines.*.foodMinutes' => ['nullable', 'integer', 'between:1,240'],
            'lines.*.days' => ['nullable', 'integer', 'between:1,365'],
            'lines.*.untilNextVisit' => ['nullable', 'boolean'],
            'lines.*.ownWords' => ['nullable', 'string', 'max:300'],
            'lines.*.ownWordsAgree' => ['nullable', 'boolean'],
            'lines.*.continuesKey' => ['nullable', 'string', 'max:64'],
            'lines.*.priorPaperId' => ['nullable', 'uuid'],
            'lines.*.priorPaperSeen' => ['nullable', 'boolean'],

            'tests' => ['present', 'array', 'max:20'],
            'tests.*.name' => ['required', 'string', 'max:120'],
            'tests.*.note' => ['nullable', 'string', 'max:200'],

            'answers' => ['present', 'array', 'max:100'],
            'answers.*.key' => ['required', 'string', 'max:200', 'distinct:strict'],
            'answers.*.text' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string, mixed> */
    public function draft(): array
    {
        /** @var array<string, mixed> $draft */
        $draft = $this->validated();
        // Every line has the same keys and real types, whatever way the page sent them.
        $draft['lines'] = array_map(static function (array $line): array {
            foreach (['everyHours', 'stepDays', 'monthDay', 'foodMinutes', 'days'] as $number) {
                $line[$number] = isset($line[$number]) ? (int) $line[$number] : null;
            }
            $line['weekDays'] = isset($line['weekDays']) ? array_map(intval(...), array_values((array) $line['weekDays'])) : null;
            foreach (['untilNextVisit', 'ownWordsAgree', 'priorPaperSeen'] as $yes) {
                $line[$yes] = filter_var($line[$yes] ?? false, FILTER_VALIDATE_BOOLEAN);
            }

            return $line;
        }, array_values((array) $draft['lines']));
        $draft['followUpAfterDays'] = isset($draft['followUpAfterDays']) ? (int) $draft['followUpAfterDays'] : null;
        $draft['facts']['age_years'] = isset($draft['facts']['age_years']) ? (int) $draft['facts']['age_years'] : null;

        return $draft;
    }
}
