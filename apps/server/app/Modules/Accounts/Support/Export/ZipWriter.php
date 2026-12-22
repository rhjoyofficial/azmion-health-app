<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Export;

use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * A zip archive built in memory (plan-WP-08 decision 30), handed straight to FileStore, which encrypts it. This class
 * writes no file. FileStore reads it through `php://temp`, which spills an archive over its memory limit into a temporary
 * file of the server in plain; no export is that big before WP-18, whose streaming has to end that. Deflate, UTF-8 names,
 * no zip64 (an export is far below 4 GB and 65,535 files).
 */
final class ZipWriter
{
    private string $body = '';

    private string $directory = '';

    private int $count = 0;

    private readonly int $time;

    private readonly int $date;

    public function __construct(CarbonImmutable $at)
    {
        $at = $at->utc();
        $this->time = ($at->hour << 11) | ($at->minute << 5) | intdiv($at->second, 2);
        $this->date = ((max(1980, $at->year) - 1980) << 9) | ($at->month << 5) | $at->day;
    }

    public function add(string $name, string $content): self
    {
        $packed = gzdeflate($content, 6);
        if ($packed === false) {
            throw new RuntimeException('the export file could not be packed');
        }
        // version 2.0, UTF-8 names (bit 11), deflate, time, date, crc, packed size, size, name length, no extra field
        $entry = pack('vvvvvVVVvv', 20, 0x0800, 8, $this->time, $this->date, crc32($content), strlen($packed), strlen($content), strlen($name), 0);
        $offset = strlen($this->body);
        $this->body .= "PK\x03\x04".$entry.$name.$packed;
        // made by 2.0, the entry, no comment, disk 0, no attributes, where the entry starts
        $this->directory .= "PK\x01\x02".pack('v', 20).$entry.pack('vvvVV', 0, 0, 0, 0, $offset).$name;
        $this->count++;

        return $this;
    }

    public function bytes(): string
    {
        return $this->body.$this->directory."PK\x05\x06".pack('vvvvVVv', 0, 0, $this->count, $this->count, strlen($this->directory), strlen($this->body), 0);
    }
}
