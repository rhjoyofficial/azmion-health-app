<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Ui\Words;
use App\Modules\Prescriptions\Enums\DoseUnit;
use App\Modules\Prescriptions\Enums\ScheduleKind;
use Illuminate\Validation\Rule;

/** The medicines and tests of a draft as a page sends them: of the writing page, and of a template that a doctor keeps (plan-WP-19 decision 10). What belongs together is looked at in DoseFields and DraftLines. */
final class DraftInput
{
    public const int MAX_LINES = 30;

    private const array ROUTES = ['oral', 'topical', 'inhaled', 'injection', 'eye', 'ear', 'nasal', 'rectal', 'other'];

    private const array FOOD = ['before_food', 'after_food', 'with_food', 'bedtime'];

    /** What a doctor types on the page, and the words above it. */
    private const array ON_PAGE = [
        'diagnosis' => 'rx_page.diagnosis',
        'adviceBn' => 'rx_page.advice.adviceBn',
        'adviceEn' => 'rx_page.advice.adviceEn',
        'followUpAfterDays' => 'rx_page.follow_up.after',
        'facts.age_years' => 'rx_page.facts.age',
        'lines.*.name' => 'rx_page.typed.name',
        'lines.*.strength' => 'rx_page.typed.strength',
        'lines.*.route' => 'rx_page.line.route',
        'lines.*.kind' => 'rx_page.line.kind',
        'lines.*.unit' => 'rx_page.line.unit',
        'lines.*.morning' => 'rx_page.line.morning',
        'lines.*.noon' => 'rx_page.line.noon',
        'lines.*.night' => 'rx_page.line.night',
        'lines.*.amount' => 'rx_page.line.amount',
        'lines.*.maxPerDay' => 'rx_page.line.most',
        'lines.*.everyHours' => 'rx_page.line.hours',
        'lines.*.stepDays' => 'rx_page.line.step',
        'lines.*.monthDay' => 'rx_page.line.month_day',
        'lines.*.foodMinutes' => 'rx_page.line.minutes',
        'lines.*.days' => 'rx_page.line.how_long',
        'lines.*.ownWords' => 'rx_page.line.own_words',
    ];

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

    /**
     * The fields under the names they have on the page: the page shows the answer of the server as it is.
     *
     * @return array<string, string>
     */
    public static function names(): array
    {
        $names = [];
        foreach (self::ON_PAGE as $field => $key) {
            $names[$field] = Words::get($key);
        }

        return $names;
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
