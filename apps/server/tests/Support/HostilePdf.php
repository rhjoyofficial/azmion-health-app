<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\FileRefused;
use App\Core\Files\PdfActiveContent;
use App\Core\Files\PdfPageCount;

/**
 * Writes a PDF byte by byte, as the hostile files of review RW11-1KA need it: objects the xref lists or not, headers
 * spelled in odd ways, anything between them and after the end. Nothing here is sound on purpose; no file is stored.
 */
final class HostilePdf
{
    public const string CATALOG = '<< /Type /Catalog /Pages 2 0 R >>';

    public const string ONE_PAGE = '<< /Type /Pages /Kids [3 0 R] /Count 1 >>';

    public const string PAGE = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] >>';

    /** A page that does not say it is one: only the page tree tells. */
    public const string UNTYPED_PAGE = '<< /Parent 2 0 R /MediaBox [0 0 595 842] >>';

    /** Chrome and Edge look for "startxref" near the end only; behind this they rebuild the file from its objects. */
    private const int OUT_OF_REACH = 6000;

    public string $bytes = "%PDF-1.7\n";

    /** @var array<int, int> object number => offset, what the xref will list */
    public array $listed = [];

    /** A sound file of one page: catalog 1, page tree 2, page 3. */
    public static function onePage(): self
    {
        return (new self)->object(1, self::CATALOG)->object(2, self::ONE_PAGE)->object(3, self::PAGE);
    }

    /** The page tree that shows 40 pages, objects 10 to 49. */
    public static function fortyPages(): string
    {
        return '<< /Type /Pages /Kids ['.implode(' ', array_map(fn (int $n): string => "{$n} 0 R", range(10, 49))).'] /Count 40 >>';
    }

    /** What stands after the end of the file so that a reader rebuilds it. */
    public static function padding(): string
    {
        return '%'.str_repeat('x', self::OUT_OF_REACH)."\n";
    }

    public static function stream(string $data, string $dictionary = '', bool $deflate = false): string
    {
        $data = $deflate ? (string) gzcompress($data, 9) : $data;

        return "<< {$dictionary}".($deflate ? ' /Filter /FlateDecode' : '').' /Length '.strlen($data)." >>\nstream\n{$data}\nendstream";
    }

    /** The start of a JPEG with three colours up to its data, which is whatever follows. */
    public static function jpeg(int $width = 8, int $height = 8): string
    {
        return "\xFF\xD8\xFF\xC0\0\x11\x08".pack('nn', $height, $width)."\x03\1\x11\0\2\x11\0\3\x11\0"
            ."\xFF\xDA\0\x0C\x03\1\0\2\0\3\0\0\x3F\0";
    }

    /** @param  array<int, string>  $objects */
    public static function objectStream(array $objects): string
    {
        [$header, $values] = ['', ''];
        foreach ($objects as $number => $value) {
            $header .= "{$number} ".strlen($values).' ';
            $values .= $value."\n";
        }

        return self::stream($header.$values, '/Type /ObjStm /N '.count($objects).' /First '.strlen($header), deflate: true);
    }

    /**
     * An xref stream with /W [1 4 2].
     *
     * @param  array<int, array{int, int, int}>  $rows  object number => [kind, field 2, field 3]
     */
    public static function xrefStream(array $rows, string $root = '1 0 R'): string
    {
        ksort($rows);
        [$index, $data] = ['', ''];
        foreach ($rows as $number => [$kind, $two, $three]) {
            $index .= "{$number} 1 ";
            $data .= chr($kind).pack('N', $two).pack('n', $three);
        }

        return self::stream($data, "/Type /XRef /Size 90 /Index [{$index}] /W [1 4 2] /Root {$root}");
    }

    public function object(int $number, string $value, bool $listed = true, ?string $header = null): self
    {
        if ($listed) {
            $this->listed[$number] = strlen($this->bytes);
        }
        $this->bytes .= ($header ?? "{$number} 0 obj")."\n{$value}\nendobj\n";

        return $this;
    }

    /** Pages 10 to 49; $header is a sprintf pattern of the object number. */
    public function pages(string $value = self::UNTYPED_PAGE, bool $listed = false, ?string $header = null): self
    {
        foreach (range(10, 49) as $number) {
            $this->object($number, $value, $listed, $header === null ? null : sprintf($header, $number));
        }

        return $this;
    }

    public function raw(string $bytes): self
    {
        $this->bytes .= $bytes;

        return $this;
    }

    /** @return array<int, array{int, int, int}> the listed objects as rows of an xref stream */
    public function rows(): array
    {
        return array_map(fn (int $offset): array => [1, $offset, 0], $this->listed);
    }

    /**
     * The file with a classic xref table.
     *
     * @param  list<int>  $free  objects the table calls free
     */
    public function end(string $trailer = '', string $after = '', ?int $size = null, string $rows = '', array $free = [], string $root = '1 0 R'): string
    {
        $at = strlen($this->bytes);
        ksort($this->listed);
        $table = "xref\n0 1\n0000000000 65535 f \n";
        foreach ($this->listed as $number => $offset) {
            $table .= "{$number} 1\n".(in_array($number, $free, true) ? '0000000000 00000 f ' : sprintf('%010d 00000 n ', $offset))."\n";
        }
        $size ??= max(array_keys($this->listed)) + 1;

        return "{$this->bytes}{$table}{$rows}trailer\n<< /Size {$size} /Root {$root}{$trailer} >>\nstartxref\n{$at}\n%%EOF\n{$after}";
    }

    /**
     * The file with an xref stream (object 80) as its xref.
     *
     * @param  array<int, array{int, int, int}>  $rows  rows beside the listed objects, or instead of them
     */
    public function endWithStream(array $rows, string $after = ''): string
    {
        $at = strlen($this->bytes);
        $stream = self::xrefStream([80 => [1, $at, 0]] + $rows + $this->rows());

        return "{$this->bytes}80 0 obj\n{$stream}\nendobj\nstartxref\n{$at}\n%%EOF\n{$after}";
    }

    /** @return resource */
    public static function open(string $pdf)
    {
        $stream = fopen('php://temp/maxmemory:33554432', 'w+b');
        assert($stream !== false);
        fwrite($stream, $pdf);
        rewind($stream);

        return $stream;
    }

    /** The number of pages, or the reason of the refusal. */
    public static function count(string $pdf): int|string
    {
        try {
            return PdfPageCount::of(self::open($pdf));
        } catch (FileRefused $refused) {
            return $refused->reason;
        }
    }

    /** The reason of the refusal of the active content check, null for a clean file. */
    public static function check(string $pdf): ?string
    {
        return PdfActiveContent::check(self::open($pdf))?->reason;
    }
}
