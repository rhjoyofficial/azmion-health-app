<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Sheets\SheetReader;
use App\Core\Sheets\SheetRefused;
use Carbon\CarbonImmutable;

/**
 * The file of the bank as rows in paisa (plan-WP-13 decision 43). It is right as a whole or refused at its first wrong line: a line that we
 * do not understand is money that we would not see.
 */
final readonly class BankFile
{
    /** Names of the bank and empty lines may stand above the headings. */
    private const int HEADINGS_WITHIN = 20;

    /** @param list<BankRow> $rows */
    private function __construct(public array $rows) {}

    /** @throws PaymentProblem bank_file_* on the field `file` (422) */
    public static function read(SheetReader $sheets, string $path, BankColumns $columns): self
    {
        $places = null;
        $widest = [];
        $rows = [];
        try {
            foreach ($sheets->lines($path) as $line => $cells) {
                if ($places !== null) {
                    if (implode('', $cells) !== '') {
                        $rows[] = self::row($line, $cells, $places);
                    }

                    continue;
                }
                $places = self::places($cells, $columns);
                $widest = count(array_filter($cells)) > count($widest) ? array_filter($cells) : $widest;
                if ($places === null && $line >= self::HEADINGS_WITHIN) {
                    break;
                }
            }
        } catch (SheetRefused $refused) {
            throw self::problem(match ($refused->reason) {
                SheetRefused::TOO_BIG => 'bank_file_too_big',
                default => 'bank_file_not_a_sheet',
            });
        }
        if ($places === null) {
            throw self::problem('bank_file_headings', ['found' => implode(', ', array_slice($widest, 0, 30))]);
        }

        return $rows === [] ? throw self::problem('bank_file_empty') : new self($rows);
    }

    /** All amounts together, before the fee. */
    public function grossPaisa(): int
    {
        return array_sum(array_map(static fn (BankRow $row): int => $row->amountPaisa, $this->rows));
    }

    /** What the bank paid us. */
    public function netPaisa(): int
    {
        return $this->grossPaisa() - array_sum(array_map(static fn (BankRow $row): int => $row->feePaisa, $this->rows));
    }

    /** Taka as a person writes them: 1,250.50. Null: that is no sum of money. */
    public static function paisa(string $text): ?int
    {
        if (preg_match('/^(-?)(\d{1,12}|\d{1,3}(?:,\d{2,3}){1,4})(?:\.(\d{1,2})0*)?$/', trim($text), $found) !== 1) {
            return null;
        }
        $paisa = (int) str_replace(',', '', $found[2]) * 100 + (int) str_pad($found[3] ?? '', 2, '0');

        return $found[1] === '-' ? -$paisa : $paisa;
    }

    /**
     * @param  list<string>  $cells
     * @return array<string, int>|null what it is => its column; null: these are not the headings
     */
    private static function places(array $cells, BankColumns $columns): ?array
    {
        $headings = array_map(self::heading(...), $cells);
        $places = [];
        foreach ($columns->toArray() as $what => $name) {
            $at = array_keys($headings, self::heading($name), true);
            if (count($at) !== 1) {
                return null;
            }
            $places[$what] = $at[0];
        }

        return $places;
    }

    private static function heading(string $text): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($text)));
    }

    /**
     * @param  list<string>  $cells
     * @param  array<string, int>  $places
     */
    private static function row(int $line, array $cells, array $places): BankRow
    {
        $cell = static fn (string $what): string => isset($places[$what]) ? $cells[$places[$what]] ?? '' : '';
        $wrong = static fn (string $what): PaymentProblem => self::problem("bank_file_line_{$what}", ['line' => $line]);

        $number = $cell('number');
        if (preg_match('~^[A-Za-z0-9][A-Za-z0-9_\-/.]{0,79}$~', $number) !== 1) {
            throw $wrong('number');
        }
        $amount = self::paisa($cell('amount')) ?? throw $wrong('amount');
        // A line of money that went back has no fee, and many files leave the cell empty.
        $fee = $cell('fee') === '' && $amount < 0 ? 0 : self::paisa($cell('fee'));
        if ($fee === null || $fee < 0) {
            throw $wrong('fee');
        }
        $day = $cell('day') === '' ? null : self::day($cell('day')) ?? throw $wrong('day');

        return new BankRow($line, $number, $amount, $fee, $day);
    }

    /** 2027-01-15, 15/01/2027, 15-01-2027 (with a time behind it or not), or the number of a day as XLSX keeps it. */
    private static function day(string $text): ?string
    {
        if (preg_match('/^\d{5}(\.\d+)?$/', $text) === 1) {
            return CarbonImmutable::create(1899, 12, 30)?->addDays((int) $text)->format('Y-m-d');
        }
        if (preg_match('~^(\d{4})-(\d{2})-(\d{2})(?:[ T].*)?$~', $text, $found) === 1) {
            [$year, $month, $day] = [(int) $found[1], (int) $found[2], (int) $found[3]];
        } elseif (preg_match('~^(\d{1,2})[/-](\d{1,2})[/-](\d{4})(?: .*)?$~', $text, $found) === 1) {
            [$year, $month, $day] = [(int) $found[3], (int) $found[2], (int) $found[1]];
        } else {
            return null;
        }

        return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }

    /** @param array<string, mixed> $facts */
    private static function problem(string $problem, array $facts = []): PaymentProblem
    {
        return new PaymentProblem($problem, 422, 'file', $facts);
    }
}
