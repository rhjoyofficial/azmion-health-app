<?php

declare(strict_types=1);

namespace App\Modules\Payments\Numbers;

use App\Core\Reports\Number;
use App\Core\Reports\Part;
use App\Core\Reports\Slice;
use App\Core\Reports\Span;
use App\Core\Reports\Unit;
use App\Modules\Payments\Contracts\MoneyFigures;
use App\Modules\Payments\Contracts\MoneySums;
use LogicException;

/** One sum of money from the books, for a tile or a line of a report. What it is stands in MoneyFigures. */
final readonly class MoneyNumber implements Number
{
    /** Its key => the sum of MoneySums. */
    public const array KINDS = ['money_paid' => 'paidTaka', 'money_back' => 'backTaka', 'money_owed' => 'owedTaka', 'money_doctors' => 'doctorsTaka',
        'money_partners' => 'partnersTaka', 'money_ours' => 'oursTaka', 'money_fees' => 'feesTaka', 'money_paid_out' => 'paidOutTaka'];

    /** @param  key-of<self::KINDS>  $kind */
    public function __construct(private MoneyFigures $books, private string $kind) {}

    public function key(): string
    {
        return $this->kind;
    }

    public function unit(): Unit
    {
        return Unit::Taka;
    }

    public function isKept(): bool
    {
        return true;
    }

    public function of(Span $span, array $by = [], array $only = []): array
    {
        $asked = [...array_column($by, 'value'), ...array_keys($only)];
        foreach (array_diff($asked, ['day', 'month', 'field']) as $part) {
            throw new LogicException("this number does not know its {$part}");
        }
        if ($asked === []) {
            return [new Slice([], $this->sum($this->books->of($span)))];
        }

        $slices = [];
        foreach ($this->rows($span, in_array(Part::Field->value, $asked, true)) as $row) {
            /** @var array<string, string|null> $all */
            $all = ['day' => $row['day'], 'month' => substr($row['day'], 0, 7), 'field' => $row['field']];
            if (array_diff_assoc($only, array_map(strval(...), $all)) !== []) {
                continue;
            }
            $parts = array_merge(...[[], ...array_map(static fn (Part $part): array => [$part->value => $all[$part->value]], $by)]);
            $key = implode('|', array_map(static fn (?string $one): string => $one ?? "\u{FFFF}", $parts));
            $slices[$key] = new Slice($parts, ($slices[$key]->value ?? 0) + $this->sum($row['sums']));
        }
        if ($by === []) {
            return [$slices[''] ?? new Slice([], 0)];
        }
        // What has none comes last, as in RowTally.
        ksort($slices, SORT_STRING);

        return array_values(array_filter($slices, static fn (Slice $one): bool => $one->value !== 0));
    }

    /** @return list<array{day: string, field: string|null, sums: MoneySums}> */
    private function rows(Span $span, bool $byField): array
    {
        if ($byField) {
            return $this->books->byField($span);
        }
        $days = $this->books->byDay($span);

        return array_map(static fn (string $day, MoneySums $sums): array => ['day' => $day, 'field' => null, 'sums' => $sums], array_keys($days), $days);
    }

    private function sum(MoneySums $sums): int
    {
        return $sums->{self::KINDS[$this->kind]};
    }
}
