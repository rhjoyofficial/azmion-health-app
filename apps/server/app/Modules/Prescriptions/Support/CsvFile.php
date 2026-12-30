<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

/** A list that somebody filled in outside (CSV, UTF-8). Every line is looked at before anything is written; what is wrong comes back with its line. */
final class CsvFile
{
    private const int LONGEST = 200;

    /**
     * @param  list<string>  $columns  exactly these, in this order
     * @param  list<string>  $needed  may not be empty
     * @return array{rows: array<int, array<string, string>>, wrong: list<string>} rows by their line in the file
     */
    public static function read(string $path, array $columns, array $needed): array
    {
        $handle = is_file($path) ? fopen($path, 'r') : false;
        if ($handle === false) {
            return ['rows' => [], 'wrong' => ["{$path}: cannot be read"]];
        }
        try {
            $head = fgetcsv($handle, escape: '') ?: [];
            $head[0] = preg_replace('/\A\xEF\xBB\xBF/', '', (string) ($head[0] ?? ''));
            if ($head !== $columns) {
                return ['rows' => [], 'wrong' => ['line 1: the columns must be '.implode(',', $columns)]];
            }
            $rows = $wrong = [];
            for ($line = 2; ($cells = fgetcsv($handle, escape: '')) !== false; $line++) {
                if ($cells === [null]) {
                    continue;
                }
                $row = count($cells) === count($columns) ? array_combine($columns, array_map(self::plain(...), $cells)) : null;
                $why = match (true) {
                    $row === null => 'has '.count($cells).' cells instead of '.count($columns),
                    ! mb_check_encoding(implode('', $cells), 'UTF-8') => 'is not UTF-8',
                    max(array_map(mb_strlen(...), $row)) > self::LONGEST => 'has a cell longer than '.self::LONGEST.' letters',
                    default => null,
                };
                $empty = $row === null ? [] : array_filter($needed, static fn (string $name): bool => $row[$name] === '');
                $why ??= $empty === [] ? null : 'has no '.implode(', ', $empty);
                if ($why !== null || $row === null) {
                    $wrong[] = "line {$line}: {$why}";
                } else {
                    $rows[$line] = $row;
                }
            }

            return ['rows' => $rows, 'wrong' => $wrong];
        } finally {
            fclose($handle);
        }
    }

    private static function plain(?string $cell): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $cell));
    }
}
