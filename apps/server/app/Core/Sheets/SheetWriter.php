<?php

declare(strict_types=1);

namespace App\Core\Sheets;

use InvalidArgumentException;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\WriterInterface;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

/**
 * Writes a table to a file row by row, never as a whole in memory (plan-WP-24 decision 11): CSV that begins with the mark Excel needs for
 * Bangla, or XLSX. A number is a number; everything else is text, and no text is ever worked out as a formula.
 */
final class SheetWriter
{
    public const array MIME = ['csv' => 'text/csv', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];

    private function __construct(private readonly WriterInterface $writer) {}

    /**
     * @param  resource|string  $to  the path of a file, or an open stream, which stays open
     * @param  string|null  $folder  a folder of SheetFolder for the parts of an XLSX while it is written; a CSV needs none
     */
    public static function open(mixed $to, string $format, ?string $folder = null): self
    {
        $writer = match ($format) {
            'csv' => new CsvWriter,
            'xlsx' => new XlsxWriter(new Options(tempFolder: $folder ?? throw new InvalidArgumentException('an XLSX is written in a folder of its own'))),
            default => throw new InvalidArgumentException("no such format: {$format}"),
        };
        is_string($to) ? $writer->openToFile($to) : $writer->openToStream($to);

        return new self($writer);
    }

    /** @param  list<int|string|null>  $cells */
    public function row(array $cells): void
    {
        $this->writer->addRow(new Row(array_map(
            static fn (int|string|null $cell): Cell => Cell::fromValue(is_string($cell) ? SafeCell::of($cell) : $cell, detectFormulas: false), $cells)));
    }

    public function close(): void
    {
        $this->writer->close();
    }
}
