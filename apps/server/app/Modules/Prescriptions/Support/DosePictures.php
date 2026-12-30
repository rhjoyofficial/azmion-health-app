<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Modules\Prescriptions\Enums\DoseUnit;

/**
 * The row of pictures of a line with its words and numbers in one language, for the paper and for the page of the patient (plan-WP-17
 * decisions 5 and 29). What stands in the row comes from DosePlan; here it gets its drawing and its words. A picture never stands alone, a
 * half is a word, and no picture needs a colour to be told from another.
 */
final readonly class DosePictures
{
    private const array DRAWINGS = ['sunrise' => 'sunrise', 'sun' => 'sun', 'moon' => 'moon', 'plate' => 'plate', 'clock_minutes' => 'clock', 'clock_hours' => 'clock'];

    /** As in a calendar here: Saturday first. */
    private const array WEEK = [6, 7, 1, 2, 3, 4, 5];

    /** A strip shows the first days of the course; a longer step is told by its number alone. */
    private const int LONGEST_STRIP_STEP = 7;

    private const int STRIP_DAYS = 8;

    public function __construct(private DosePlan $plan) {}

    /** @return list<PictureCell> */
    public function cells(DoseLine $line, string $locale): array
    {
        $words = new DoseWords($locale);

        return array_map(fn (array $one): PictureCell => $this->cell($one, $line, $words, $locale), $this->plan->pictures($line));
    }

    /** @param  array{picture: string, amount?: string, step?: int, days?: list<int>, day?: int, hours?: int, minutes?: int, when?: string}  $one */
    private function cell(array $one, DoseLine $line, DoseWords $words, string $locale): PictureCell
    {
        $picture = $one['picture'];
        $label = static fn (string $key, array $values = []): string => RxText::in($locale, "rx_paper.picture.{$key}", $values);
        $tenths = (int) DoseAmount::tenths($one['amount'] ?? null);
        // A bare number means tablets or capsules to everybody; of anything else the unit stands with it.
        $isBare = $tenths === 0 || in_array($line->unit, [DoseUnit::Tablet, DoseUnit::Capsule], true);
        $number = static fn (): string => $isBare ? $words->number($tenths, $line->unit) : $words->amount($tenths, $line->unit);
        [$under, $value, $boxes] = match ($picture) {
            'sunrise', 'sun', 'moon', 'amount', 'at_most' => [$label($picture), $number(), []],
            'word_as_needed', 'word_once' => [null, $label($picture), []],
            'plate' => [null, $words->get('food.'.($one['when'] ?? '')), []],
            'clock_minutes' => [null, $words->count('minutes', $one['minutes'] ?? 0), []],
            'clock_hours' => [$label('every'), $words->count('hours', $one['hours'] ?? 0), []],
            'calendar_sheet' => [$label('every_month'), (string) ($one['day'] ?? 0), []],
            'week' => [null, null, array_map(static fn (int $day): array => ['text' => $label("day.{$day}"), 'on' => in_array($day, $one['days'] ?? [], true)], self::WEEK)],
            'day_strip' => [$label('every_days', ['step' => $words->ordinal($one['step'] ?? 1)]), null, $this->strip($one['step'] ?? 1)],
            default => [null, null, []],
        };

        return new PictureCell($picture, self::DRAWINGS[$picture] ?? null, $under, $value, $boxes);
    }

    /** @return list<array{text: string, on: bool}> */
    private function strip(int $step): array
    {
        return $step > self::LONGEST_STRIP_STEP ? [] : array_map(
            static fn (int $day): array => ['text' => (string) $day, 'on' => ($day - 1) % $step === 0], range(1, self::STRIP_DAYS));
    }
}
