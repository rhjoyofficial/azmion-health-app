<?php

declare(strict_types=1);

use App\Core\Sheets\SheetWriter;
use Illuminate\Support\Facades\File;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

/* A table that we give out (plan-WP-24 decision 11), read back with a reader: numbers stay numbers, and no text is ever a formula. */

beforeEach(function (): void {
    $this->folder = sys_get_temp_dir().'/w24-sheet-'.bin2hex(random_bytes(6));
    mkdir($this->folder, 0700);
});

afterEach(fn () => File::deleteDirectory($this->folder));

/**
 * @param  list<list<int|string|null>>  $rows
 * @return list<list<Cell>>
 */
function wp24a_written(string $folder, string $format, array $rows): array
{
    $sheet = SheetWriter::open("{$folder}/table", $format, $folder);
    array_map($sheet->row(...), $rows);
    $sheet->close();

    $reader = $format === 'csv' ? new CsvReader : new XlsxReader;
    $reader->open("{$folder}/table");
    $read = [];
    foreach ($reader->getSheetIterator() as $page) {
        foreach ($page->getRowIterator() as $row) {
            $read[] = array_values($row->cells);
        }
    }
    $reader->close();

    return $read;
}

it('keeps numbers, Bangla and empty cells as they are', function (string $format): void {
    $read = wp24a_written($this->folder, $format, [['দিন', 'Sum'], ['2027-01-15', -1250], [null, 0]]);
    $values = array_map(static fn (array $cells): array => array_map(static fn (Cell $cell): string => (string) $cell->getValue(), $cells), $read);

    expect($values[0])->toBe(['দিন', 'Sum'])->and($values[1])->toBe(['2027-01-15', '-1250'])->and(end($values[2]))->toBe('0');
    if ($format === 'xlsx') {
        expect($read[1][1])->toBeInstanceOf(Cell\NumericCell::class)->and($read[1][0])->toBeInstanceOf(Cell\StringCell::class);
    }
})->with(['csv', 'xlsx']);

it('gives out no cell that a program would work out', function (string $format, string $text): void {
    $read = wp24a_written($this->folder, $format, [[$text, 1]]);

    expect($read[0][0])->not->toBeInstanceOf(Cell\FormulaCell::class)->and($read[0][0]->getValue())->toBe("'{$text}");
})->with(['csv', 'xlsx'])->with(['=HYPERLINK("http://bad.example","open")', '+8801712345678', '-1+1', '@SUM(A1:A9)', "\t=1+1", "\r=1+1"]);

it('begins a CSV with the mark Excel needs for Bangla', function (): void {
    wp24a_written($this->folder, 'csv', [['দিন']]);

    expect(substr((string) file_get_contents("{$this->folder}/table"), 0, 3))->toBe("\xEF\xBB\xBF");
});

it('knows two formats and no other', function (): void {
    SheetWriter::open("{$this->folder}/table", 'ods', $this->folder);
})->throws(InvalidArgumentException::class);
