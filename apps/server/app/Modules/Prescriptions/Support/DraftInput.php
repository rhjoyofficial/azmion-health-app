<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Modules\Prescriptions\Enums\DoseUnit;
use App\Modules\Prescriptions\Enums\ScheduleKind;
use Illuminate\Validation\Rule;

/** The medicines and tests of a draft as a page sends them: of the writing page, and of a template that a doctor keeps (plan-WP-19 decision 10). What belongs together is looked at in DoseFields and DraftLines. */
final class DraftInput
{
    public const int MAX_LINES = 30;

    private const array ROUTES = ['oral', 'topical', 'inhaled', 'injection', 'eye', 'ear', 'nasal', 'rectal', 'other'];

    private const array FOOD = ['before_food', 'after_food', 'with_food', 'bedtime'];

    /** @return array<string, mixed> */
    public static function lineRules(): array
    {
        $amount = ['nullable', 'string', 'regex:/\A\d{1,4}(\.\d)?\z/'];

        return [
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
        ];
    }

    /** @return array<string, mixed> */
    public static function testRules(): array
    {
        return [
            'tests' => ['present', 'array', 'max:20'],
            'tests.*.name' => ['required', 'string', 'max:120'],
            'tests.*.note' => ['nullable', 'string', 'max:200'],
        ];
    }

    /**
     * Every line has the same keys and real types, whatever way the page sent them.
     *
     * @param  array<array-key, mixed>  $lines
     * @return list<array<string, mixed>>
     */
    public static function lines(array $lines): array
    {
        return array_map(static function (array $line): array {
            foreach (['everyHours', 'stepDays', 'monthDay', 'foodMinutes', 'days'] as $number) {
                $line[$number] = isset($line[$number]) ? (int) $line[$number] : null;
            }
            $line['weekDays'] = isset($line['weekDays']) ? array_map(intval(...), array_values((array) $line['weekDays'])) : null;
            foreach (['untilNextVisit', 'ownWordsAgree', 'priorPaperSeen'] as $yes) {
                $line[$yes] = filter_var($line[$yes] ?? false, FILTER_VALIDATE_BOOLEAN);
            }

            return $line;
        }, array_values($lines));
    }
}
