<?php

declare(strict_types=1);

namespace App\Core\Sheets;

use Generator;
use XMLReader;
use ZipArchive;

/**
 * Reads a table that somebody gives us (CSV text or the first page of an XLSX file) as plain text, line by line (plan-WP-13 decision 43). What
 * it is, is told from the bytes. Nothing in it is ever worked out: a cell with a formula comes as "=" and its text, so a caller that wants a
 * number refuses it. No outside entity, no file that unpacks into more than MAX_UNPACKED, no more lines than MAX_LINES.
 */
final class SheetReader
{
    public const int MAX_BYTES = 5 * 1024 * 1024;

    public const int MAX_LINES = 20_000;

    private const int MAX_UNPACKED = 60 * 1024 * 1024;

    private const int MAX_PARTS = 500;

    private const int MAX_COLUMNS = 100;

    private const int MAX_CELL = 2_000;

    private const string UTF8_BOM = "\xEF\xBB\xBF";

    /**
     * @return Generator<int, list<string>> number of the line in the file => its cells
     *
     * @throws SheetRefused while reading: a caller that keeps nothing before the end keeps nothing of a refused file
     */
    public function lines(string $path): Generator
    {
        $size = is_file($path) ? filesize($path) : false;
        if ($size === false || $size === 0) {
            throw new SheetRefused(SheetRefused::NOT_A_SHEET);
        }
        if ($size > self::MAX_BYTES) {
            throw new SheetRefused(SheetRefused::TOO_BIG);
        }
        $lines = str_starts_with((string) file_get_contents($path, length: 4), "PK\x03\x04") ? $this->xlsx($path) : $this->csv($path);
        $count = 0;
        foreach ($lines as $number => $cells) {
            if (++$count > self::MAX_LINES) {
                throw new SheetRefused(SheetRefused::TOO_BIG);
            }
            yield $number => array_map(static fn (string $cell): string => trim(mb_substr($cell, 0, self::MAX_CELL)), $cells);
        }
    }

    /** @return Generator<int, list<string>> */
    private function csv(string $path): Generator
    {
        $text = (string) file_get_contents($path);
        // Text only: a picture or a PDF has a zero byte or is no UTF-8.
        if (str_contains($text, "\0") || ! mb_check_encoding($text, 'UTF-8') || str_starts_with($text, '%PDF-')) {
            throw new SheetRefused(SheetRefused::NOT_A_SHEET);
        }
        $text = str_starts_with($text, self::UTF8_BOM) ? substr($text, strlen(self::UTF8_BOM)) : $text;
        $separator = self::separator($text);
        $stream = fopen('php://temp', 'r+b') ?: throw new SheetRefused(SheetRefused::NOT_A_SHEET);
        try {
            fwrite($stream, $text);
            rewind($stream);
            $number = 0;
            while (($cells = fgetcsv($stream, null, $separator, '"', '')) !== false) {
                $number++;
                if (count($cells) > self::MAX_COLUMNS) {
                    throw new SheetRefused(SheetRefused::TOO_BIG);
                }
                yield $number => array_map(strval(...), $cells);
            }
        } finally {
            fclose($stream);
        }
    }

    /** The one that stands most often in the first lines. */
    private static function separator(string $text): string
    {
        $head = substr($text, 0, 4096);
        $counts = [',' => substr_count($head, ','), ';' => substr_count($head, ';'), "\t" => substr_count($head, "\t")];
        arsort($counts);

        return (string) array_key_first($counts);
    }

    /** @return Generator<int, list<string>> */
    private function xlsx(string $path): Generator
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new SheetRefused(SheetRefused::NOT_A_SHEET);
        }
        try {
            $pages = [];
            for ($at = 0; $at < min($zip->numFiles, self::MAX_PARTS + 1); $at++) {
                $name = (string) $zip->getNameIndex($at);
                if (preg_match('~^xl/worksheets/sheet(\d{1,4})\.xml$~', $name, $found) === 1) {
                    $pages[(int) $found[1]] = $name;
                }
            }
            if ($zip->numFiles > self::MAX_PARTS) {
                throw new SheetRefused(SheetRefused::TOO_BIG);
            }
            if ($pages === []) {
                throw new SheetRefused(SheetRefused::NOT_A_SHEET);
            }
            $left = self::MAX_UNPACKED;
            $texts = $zip->locateName('xl/sharedStrings.xml') === false ? [] : $this->sharedTexts($this->unpacked($zip, 'xl/sharedStrings.xml', $left));
            yield from $this->page($this->unpacked($zip, $pages[min(array_keys($pages))], $left), $texts);
        } finally {
            $zip->close();
        }
    }

    /**
     * One part of the packed file, as a file of its own. Counted while it is unpacked: the size that the packed file says of itself may be a lie.
     *
     * @return resource
     */
    private function unpacked(ZipArchive $zip, string $name, int &$left)
    {
        $from = $zip->getStream($name);
        $to = tmpfile();
        if ($from === false || $to === false) {
            throw new SheetRefused(SheetRefused::NOT_A_SHEET);
        }
        try {
            while (! feof($from)) {
                $piece = (string) fread($from, 65_536);
                $left -= strlen($piece);
                if ($left < 0) {
                    throw new SheetRefused(SheetRefused::TOO_BIG);
                }
                fwrite($to, $piece);
            }
        } finally {
            fclose($from);
        }
        fflush($to);

        return $to;
    }

    /**
     * @param  resource  $part
     * @return list<string>
     */
    private function sharedTexts($part): array
    {
        $texts = [];
        foreach ($this->nodes($part) as $reader) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'si') {
                $texts[] = mb_substr($reader->readString(), 0, self::MAX_CELL);
            }
        }

        return $texts;
    }

    /**
     * @param  resource  $part
     * @param  list<string>  $texts
     * @return Generator<int, list<string>>
     */
    private function page($part, array $texts): Generator
    {
        $line = 0;
        $cells = [];
        [$at, $kind, $value, $formula] = [0, 'n', '', null];
        foreach ($this->nodes($part) as $reader) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                switch ($reader->localName) {
                    case 'row':
                        $line = max($line + 1, (int) $reader->getAttribute('r'));
                        $cells = [];
                        $at = -1;
                        break;
                    case 'c':
                        $at = self::column((string) $reader->getAttribute('r')) ?? $at + 1;
                        [$kind, $value, $formula] = [$reader->getAttribute('t') ?? 'n', '', null];
                        break;
                    case 'f':
                        $formula = $reader->readString();
                        break;
                    case 'v':
                    case 'is':
                        $value = $reader->readString();
                        break;
                }
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'c') {
                $text = match (true) {
                    $formula !== null => "={$formula}",
                    $kind === 's' => $texts[(int) $value] ?? throw new SheetRefused(SheetRefused::NOT_A_SHEET),
                    $kind === 'n' => self::number($value),
                    default => $value,
                };
                if ($text !== '') {
                    if ($at >= self::MAX_COLUMNS) {
                        throw new SheetRefused(SheetRefused::TOO_BIG);
                    }
                    $cells[$at] = $text;
                }
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'row' && $cells !== []) {
                $row = array_fill(0, max(array_keys($cells)) + 1, '');
                yield $line => array_values(array_replace($row, $cells));
            }
        }
    }

    /**
     * Every node of this part. A part with a document type is refused before one entity of it is looked at.
     *
     * @param  resource  $part
     * @return Generator<int, XMLReader>
     */
    private function nodes($part): Generator
    {
        $before = libxml_use_internal_errors(true);
        $reader = XMLReader::open(stream_get_meta_data($part)['uri'] ?? '', null, LIBXML_NONET);
        if (! $reader instanceof XMLReader) {
            throw new SheetRefused(SheetRefused::NOT_A_SHEET);
        }
        try {
            while ($reader->read()) {
                if (in_array($reader->nodeType, [XMLReader::DOC_TYPE, XMLReader::ENTITY_REF, XMLReader::ENTITY], true)) {
                    throw new SheetRefused(SheetRefused::HOSTILE);
                }
                yield $reader;
            }
            if (libxml_get_errors() !== []) {
                throw new SheetRefused(SheetRefused::NOT_A_SHEET);
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($before);
            fclose($part);
        }
    }

    /** "C7" => 2; null when the cell does not say where it stands */
    private static function column(string $place): ?int
    {
        if (preg_match('/^([A-Z]{1,3})\d+$/', $place, $found) !== 1) {
            return null;
        }
        $column = 0;
        foreach (str_split($found[1]) as $letter) {
            $column = $column * 26 + ord($letter) - 64;
        }

        return $column - 1;
    }

    /** XLSX writes 499.99 as 499.99000000000001: what a person sees there has six places at most. */
    private static function number(string $value): string
    {
        if (! is_numeric($value)) {
            return $value;
        }
        $text = sprintf('%.6F', (float) $value);

        return rtrim(rtrim($text, '0'), '.');
    }
}
