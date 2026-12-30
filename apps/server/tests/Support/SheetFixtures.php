<?php

declare(strict_types=1);

namespace Tests\Support;

use LogicException;
use ZipArchive;

/** Files with a table, as a bank sends them, and as somebody would send them who means us harm. */
final class SheetFixtures
{
    private const string HEAD = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

    /** @param list<list<string>> $rows */
    public static function csv(array $rows, string $separator = ','): string
    {
        return self::file(implode("\r\n", array_map(static fn (array $cells): string => implode($separator, $cells), $rows)));
    }

    /**
     * A small XLSX: a number stays a number, "=..." is a formula with the value 1, everything else is shared text.
     *
     * @param  list<list<string|int|float>>  $rows
     * @param  array<string, string>  $more  parts to add or to put in place of ours
     */
    public static function xlsx(array $rows, array $more = []): string
    {
        $texts = [];
        $lines = '';
        foreach ($rows as $at => $cells) {
            $lines .= '<row r="'.($at + 1).'">';
            foreach ($cells as $column => $cell) {
                $place = chr(65 + $column).($at + 1);
                if (is_string($cell) && str_starts_with($cell, '=')) {
                    $lines .= "<c r=\"{$place}\"><f>".htmlspecialchars(substr($cell, 1), ENT_XML1).'</f><v>1</v></c>';
                } elseif (is_string($cell)) {
                    $texts[] = '<si><t>'.htmlspecialchars($cell, ENT_XML1).'</t></si>';
                    $lines .= "<c r=\"{$place}\" t=\"s\"><v>".(count($texts) - 1).'</v></c>';
                } else {
                    $lines .= "<c r=\"{$place}\"><v>{$cell}</v></c>";
                }
            }
            $lines .= '</row>';
        }

        return self::zip([
            '[Content_Types].xml' => self::HEAD.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>',
            'xl/sharedStrings.xml' => self::HEAD.'<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.implode('', $texts).'</sst>',
            'xl/worksheets/sheet1.xml' => self::HEAD.'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$lines.'</sheetData></worksheet>',
            ...$more,
        ]);
    }

    /** @param array<string, string> $parts */
    public static function zip(array $parts): string
    {
        $path = self::file('');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE) === true || throw new LogicException('no zip');
        foreach ($parts as $name => $text) {
            $zip->addFromString($name, $text);
        }
        $zip->close();

        return $path;
    }

    public static function file(string $text): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'sheet');
        file_put_contents($path, $text);
        register_shutdown_function(static fn (): bool => ! is_file($path) || unlink($path));

        return $path;
    }
}
