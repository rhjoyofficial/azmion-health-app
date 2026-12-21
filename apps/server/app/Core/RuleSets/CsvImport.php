<?php

declare(strict_types=1);

namespace App\Core\RuleSets;

/**
 * Reads a rule data CSV file (plan-WP-09 decision 20): UTF-8 with an optional byte order mark, comma separated,
 * quoted as a spreadsheet writes it, a header line naming the kind's columns in any order, at most 1 MB and 5,000
 * lines. A problem with the whole file is refused here at once; a line that is not valid UTF-8 or has the wrong
 * number of cells comes back as a line problem, so the caller lists it with the others. Cells stay text exactly as
 * typed: nothing is evaluated, a cell that starts with = + - or @ included (a spreadsheet formula is never run here,
 * and the export is not this file's concern). Blank lines are skipped. Line numbers are the file's own (the header is
 * line 1; a quoted cell that holds a line break counts its lines).
 *
 * @phpstan-type CsvLine array{line: int, cells: array<string, string>|null, problem: string|null}
 */
final class CsvImport
{
    public const int MAX_BYTES = 1048576;

    public const int MAX_LINES = 5000;

    /**
     * @param  list<string>  $columns  the kind's columns (RuleEntries::columns())
     * @return list<CsvLine> the data lines, in file order
     *
     * @throws RuleSetImportFailed a problem with the whole file
     */
    public static function read(string $contents, array $columns): array
    {
        if (strlen($contents) > self::MAX_BYTES) {
            throw new RuleSetImportFailed('The file is larger than 1 MB: split it into smaller files.');
        }
        if (str_starts_with($contents, "\u{FEFF}")) {
            $contents = substr($contents, 3);
        }
        // One line end everywhere (a spreadsheet on Windows writes CRLF).
        $contents = str_replace("\r\n", "\n", $contents);
        if (trim($contents) === '') {
            throw new RuleSetImportFailed('The file is empty: it needs a header line naming the columns ('.implode(', ', $columns).').');
        }

        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new RuleSetImportFailed('The file could not be read.');
        }
        fwrite($stream, $contents);
        rewind($stream);

        try {
            return self::lines($stream, $contents, $columns);
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param  resource  $stream
     * @param  list<string>  $columns
     * @return list<CsvLine>
     */
    private static function lines($stream, string $contents, array $columns): array
    {
        $header = null;
        $lines = [];
        $lineNo = 1;
        $offset = 0;
        while (($record = fgetcsv($stream, null, ',', '"', '')) !== false) {
            $next = (int) ftell($stream);
            $startLine = $lineNo;
            $lineNo += substr_count(substr($contents, $offset, $next - $offset), "\n");
            $offset = $next;

            $cells = array_map(fn (?string $cell): string => (string) $cell, $record);
            if (implode('', $cells) === '') {
                continue; // a blank line
            }
            if ($header === null) {
                $header = self::header($cells, $columns);

                continue;
            }
            if (count($lines) === self::MAX_LINES) {
                throw new RuleSetImportFailed('The file holds more than 5000 lines: split it into smaller files.');
            }
            $lines[] = self::line($startLine, $cells, $header);
        }

        if ($header === null) {
            throw new RuleSetImportFailed('The file has no header line naming the columns ('.implode(', ', $columns).').');
        }

        return $lines;
    }

    /**
     * The header's columns in file order, refused unless it names every column of the kind exactly once.
     *
     * @param  list<string>  $cells
     * @param  list<string>  $columns
     * @return list<string>
     */
    private static function header(array $cells, array $columns): array
    {
        $named = array_map(fn (string $cell): string => trim($cell), $cells);
        $twice = array_keys(array_filter(array_count_values($named), fn (int $count): bool => $count > 1));
        $missing = array_values(array_diff($columns, $named));
        $unknown = array_values(array_diff($named, $columns));

        $problems = [];
        if ($missing !== []) {
            $problems[] = 'it lacks '.implode(', ', $missing);
        }
        if ($unknown !== []) {
            $problems[] = 'it names columns this list does not have: '.implode(', ', $unknown);
        }
        if ($twice !== []) {
            $problems[] = 'it names '.implode(', ', $twice).' twice';
        }
        if ($problems !== []) {
            throw new RuleSetImportFailed('The header line must name these columns once each ('.implode(', ', $columns).'): '.implode('; ', $problems).'.');
        }

        return $named;
    }

    /**
     * @param  list<string>  $cells
     * @param  list<string>  $header
     * @return CsvLine
     */
    private static function line(int $lineNo, array $cells, array $header): array
    {
        foreach ($cells as $cell) {
            if (! mb_check_encoding($cell, 'UTF-8')) {
                return ['line' => $lineNo, 'cells' => null, 'problem' => 'This line is not valid UTF-8 text: save the file as "CSV UTF-8".'];
            }
        }
        if (count($cells) !== count($header)) {
            return ['line' => $lineNo, 'cells' => null, 'problem' => 'This line has '.count($cells).' cells; the header has '.count($header).'.'];
        }

        return ['line' => $lineNo, 'cells' => array_combine($header, $cells), 'problem' => null];
    }
}
