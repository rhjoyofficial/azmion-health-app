<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Export;

use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * The zip of an export (plan-WP-08 decision 30, plan-WP-18 decision 51), written piece by piece to a work file in the temp
 * folder of the server and handed to FileStore, which encrypts it. The work file holds a health record in plain, so it has
 * no name from the start: it is gone when it is closed, and also when the worker is killed half way.
 *
 * Texts are packed (deflate); stored files go in as they are, because pictures and PDFs are packed already. UTF-8 names, no
 * zip64: what does not fit into a plain zip is refused.
 */
final class ZipWriter
{
    /** Below the 4 GB and the 65,535 entries a zip without zip64 can hold. */
    public const int MAX_BYTES = 3_500_000_000;

    public const int MAX_FILES = 60_000;

    private const int DEFLATED = 8;

    private const int STORED = 0;

    /** Where the checksum stands in the header of an entry. */
    private const int CHECKSUM_AT = 14;

    /** @var resource */
    private $file;

    private int $size = 0;

    private string $directory = '';

    private int $count = 0;

    private readonly int $time;

    private readonly int $date;

    public function __construct(CarbonImmutable $at)
    {
        $at = $at->utc();
        $this->time = ($at->hour << 11) | ($at->minute << 5) | intdiv($at->second, 2);
        $this->date = ((max(1980, $at->year) - 1980) << 9) | ($at->month << 5) | $at->day;

        $file = tmpfile();
        if ($file === false || ! unlink((string) (stream_get_meta_data($file)['uri'] ?? ''))) {
            throw new RuntimeException('the work file of the export could not be made');
        }
        $this->file = $file;
    }

    /** @throws RuntimeException when so many files or bytes do not fit into one zip */
    public static function assertFits(int $files, int $bytes): void
    {
        if ($files > self::MAX_FILES || $bytes > self::MAX_BYTES) {
            throw new RuntimeException("the export is too big for one zip: {$files} files, {$bytes} bytes");
        }
    }

    public function add(string $name, string $content): self
    {
        $packed = gzdeflate($content, 6);
        if ($packed === false) {
            throw new RuntimeException('the export file could not be packed');
        }
        $entry = $this->entry($name, self::DEFLATED, crc32($content), strlen($packed), strlen($content));
        $this->list($name, $entry);
        $this->write("PK\x03\x04".$entry.$name);
        $this->write($packed);

        return $this;
    }

    /**
     * A file as it is, chunk by chunk. Its checksum is known only at the end, so the header is written first without it.
     *
     * @param  iterable<string>  $chunks
     */
    public function addStored(string $name, iterable $chunks, int $bytes): self
    {
        $start = $this->size;
        $this->write("PK\x03\x04".$this->entry($name, self::STORED, 0, $bytes, $bytes).$name);

        $content = $this->size;
        $checksum = hash_init('crc32b');
        foreach ($chunks as $chunk) {
            hash_update($checksum, $chunk);
            $this->write($chunk);
        }
        if ($this->size - $content !== $bytes) {
            throw new RuntimeException('a file of the export has another size than its row says');
        }

        $crc = (int) hexdec(hash_final($checksum));
        if (fseek($this->file, $start + self::CHECKSUM_AT) !== 0 || fwrite($this->file, pack('V', $crc)) !== 4 || fseek($this->file, 0, SEEK_END) !== 0) {
            throw new RuntimeException('the work file of the export could not be written');
        }
        $this->list($name, $this->entry($name, self::STORED, $crc, $bytes, $bytes), $start);

        return $this;
    }

    /**
     * Ends the zip.
     *
     * @return resource the whole of it, from its first byte; close() ends its life
     */
    public function finish()
    {
        $start = $this->size;
        $length = strlen($this->directory);
        $this->write($this->directory."PK\x05\x06".pack('vvvvVVv', 0, 0, $this->count, $this->count, $length, $start, 0));
        rewind($this->file);

        return $this->file;
    }

    public function close(): void
    {
        if (is_resource($this->file)) {
            fclose($this->file);
        }
    }

    /** version 2.0, UTF-8 names (bit 11), method, time, date, checksum, size in the zip, size, name length, no extra field */
    private function entry(string $name, int $method, int $crc, int $packed, int $bytes): string
    {
        return pack('vvvvvVVVvv', 20, 0x0800, $method, $this->time, $this->date, $crc, $packed, $bytes, strlen($name), 0);
    }

    /** The line of an entry in the list at the end of the zip: made by 2.0, the entry, no comment, disk 0, no attributes, where it starts. */
    private function list(string $name, string $entry, ?int $start = null): void
    {
        $this->directory .= "PK\x01\x02".pack('v', 20).$entry.pack('vvvVV', 0, 0, 0, 0, $start ?? $this->size).$name;
        $this->count++;
    }

    private function write(string $bytes): void
    {
        self::assertFits($this->count, $this->size + strlen($bytes));
        // A full disk writes less than it was given.
        if (fwrite($this->file, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('the work file of the export could not be written');
        }
        $this->size += strlen($bytes);
    }
}
