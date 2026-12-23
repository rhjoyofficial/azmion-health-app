<?php

declare(strict_types=1);

use App\Core\Files\FileRefused;
use App\Core\Files\PdfActiveContent;
use Tests\Support\HostilePdf;

/*
 * What the second look at the PDF check found (review RW11-1KA2, plan-WP-11 R13): names that real readers end earlier than
 * the file spec does, offsets counted from the "%PDF-" marker, and files that pile up memory. The check is the second
 * layer, so what it cannot decide it refuses. Every file is written here, none is stored.
 */

/**
 * The bytes after "/JavaScript" with which a reader still takes the key for JavaScript. Measured on 23 December 2026 with
 * PDFium 156.0.8076.0 (Chrome, Edge), poppler 25.07.0 and MuPDF 1.28.2, all 256 bytes one by one: written as they are,
 * and as a "#xx" escape. "none" is the name with nothing after it.
 */
const WP11KF2_READ_AS_JAVASCRIPT = [
    'raw' => [
        'PDFium' => '00 09 0A 0C 0D 20 80 FF',
        'poppler' => '00 09 0A 0C 0D 20',
        'MuPDF' => '00 09 0A 0C 0D 20',
    ],
    'escaped' => [
        'PDFium' => '',
        'poppler' => '00',
        'MuPDF' => '',
    ],
];

/** One page, and a catalog whose /Names holds a script under "/JavaScript" and the bytes after it. */
function wp11kf2_script(string $after): string
{
    return (new HostilePdf)
        ->object(1, "<< /Type /Catalog /Pages 2 0 R /Names << /JavaScript{$after} << /Names [(a) 4 0 R] >> >> >>")
        ->object(2, HostilePdf::ONE_PAGE)->object(3, HostilePdf::PAGE)->object(4, '<< /A 1 >>')->end();
}

/** Runs the count and gives [answer, peak megabytes above the start]. */
function wp11kf2_measure(string $pdf): array
{
    $stream = HostilePdf::open($pdf);
    unset($pdf);
    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_usage();
    try {
        $answer = PdfActiveContent::pages($stream);
    } catch (FileRefused $refused) {
        $answer = $refused->reason;
    }

    return [$answer, (memory_get_peak_usage() - $before) / 1048576];
}

describe('a name ends where a real reader ends it', function (): void {
    it('refuses every byte after an active name with which a reader runs it', function (string $written): void {
        $passed = [];
        foreach (range(0, 255) as $byte) {
            $answer = HostilePdf::check(wp11kf2_script($written === 'raw' ? chr($byte) : sprintf('#%02X', $byte)));
            if ($answer !== 'active_content') {
                $passed[] = sprintf('%02X', $byte);
            }
        }
        $read = explode(' ', trim(implode(' ', WP11KF2_READ_AS_JAVASCRIPT[$written])));

        expect(array_values(array_intersect($passed, $read)))->toBe([]);
    })->with(['raw', 'escaped']);

    it('still reads a longer name as another name', function (string $after): void {
        expect(HostilePdf::check(wp11kf2_script($after)))->toBeNull();
    })->with(['a letter' => 's', 'a digit' => '1', 'an escaped letter' => '#73', 'a letter past ASCII' => "\xC3\xA9", 'an escaped 0x80' => '#80']);

    it('refuses an active name of each kind, in the file and in an object stream', function (string $end): void {
        foreach (['/JS', '/Launch', '/EF', '/EmbeddedFiles', '/#4a#53'] as $name) {
            $value = "<< {$name}{$end} 5 0 R >>";
            expect([$name, HostilePdf::check(HostilePdf::onePage()->object(4, $value)->end())])->toBe([$name, 'active_content'])
                ->and([$name, HostilePdf::check(HostilePdf::onePage()->object(70, HostilePdf::objectStream([4 => $value]))->end())])->toBe([$name, 'active_content']);
        }
        $open = (new HostilePdf)->object(1, "<< /Type /Catalog /Pages 2 0 R /OpenAction{$end} 5 0 R >>")
            ->object(2, HostilePdf::ONE_PAGE)->object(3, HostilePdf::PAGE)->end();

        expect(HostilePdf::count($open))->toBe('active_content')
            ->and(HostilePdf::check(HostilePdf::onePage()->object(4, "<< /Encrypt{$end} 5 0 R >>")->end()))->toBe('pdf_encrypted');
    })->with(['0x80' => "\x80", '0xFF' => "\xFF", 'NUL' => "\0", 'an escaped NUL' => '#00', '0x80 and more' => "\x80abc", 'an escaped NUL and more' => '#00abc']);

    it('searches a broken stream with the same ends', function (string $end): void {
        $pdf = HostilePdf::onePage()->object(4, HostilePdf::stream("(open /JS{$end} (a)"))->end();

        expect(HostilePdf::check($pdf))->toBe('active_content');
    })->with(['r3 0x80' => "\x80", '0xFF' => "\xFF", 'NUL' => "\0", 'r3 an escaped NUL' => '#00', 'an escaped NUL and more' => '#00abc']);

    it('n04 refuses a page tree whose keys end in two places', function (string $end, bool $first): void {
        $kids = implode(' ', array_map(fn (int $n): string => "{$n} 0 R", range(10, 49)));
        $other = "/Kids{$end} [{$kids}] /Count{$end} 40";
        $tree = $first ? "<< /Type /Pages {$other} /Kids [3 0 R] /Count 1 >>" : "<< /Type /Pages /Kids [3 0 R] /Count 1 {$other} >>";
        $pdf = (new HostilePdf)->object(1, HostilePdf::CATALOG)->object(2, $tree)->object(3, HostilePdf::PAGE)->pages(listed: true)->end();

        expect(HostilePdf::count($pdf))->toBe('pdf_unreadable');
    })->with(['0x80' => "\x80", '0xFF' => "\xFF", 'an escaped NUL' => '#00'])->with(['the hidden tree first' => true, 'last' => false]);

    it('n06 refuses an object stream only one reader knows as one, and words with such bytes', function (string $object): void {
        expect(HostilePdf::check(HostilePdf::onePage()->object(70, $object)->end()))->toBe('pdf_unreadable');
    })->with([
        'an object stream' => fn (): string => HostilePdf::stream('1 0 << /Type /Catalog >>', "/Type\x80 /ObjStm /N\x80 1 /First\x80 4", deflate: true),
        'a reference' => "<< /A 5\x800\x80R >>",
        'an object header' => "<< /A 1 >>\nendobj\n1\xFF0\xFFobj\n<< /B 1 >>",
    ]);

    it('takes honest names in other letters', function (string $name): void {
        $pdf = HostilePdf::onePage()->object(4, "<< /Type /Font /BaseFont /{$name} /{$name} 5 >>")->object(5, HostilePdf::stream("BT /{$name} 12 Tf ET"))->end();

        expect(HostilePdf::check($pdf))->toBeNull()
            ->and(HostilePdf::count($pdf))->toBe(1);
    })->with([
        'Bangla, UTF-8, its bytes hold 0x80' => 'ABCDEF+সোলায়মানলিপি-ঀ',
        'Bangla, escaped' => fn (): string => 'ABCDEF+'.implode('', array_map(fn (string $byte): string => '#'.bin2hex($byte), str_split('সোলায়মানলিপি-ঀ'))),
        'Chinese, UTF-8, its bytes hold 0x80' => 'ABCDEF+一宋体',
        'Chinese, GBK' => "ABCDEF+\xCB\xCE\xCC\xE5",
        'an escaped 0x80 after a letter' => 'Font#80',
        'a name longer than any reader keeps' => str_repeat('a', 5000),
    ]);
});

describe('offsets count from the marker, as readers count them', function (): void {
    it('takes a few bytes before the marker', function (string $before): void {
        $pdf = $before.HostilePdf::onePage()->end();

        expect(HostilePdf::check($pdf))->toBeNull()
            ->and(HostilePdf::count($pdf))->toBe(1);
    })->with([
        'nothing' => '',
        'h a line end' => "\n",
        'a byte order mark' => "\xEF\xBB\xBF",
        'a printer job' => "\x1B%-12345X@PJL JOB\r\n@PJL ENTER LANGUAGE=PDF\r\n",
        'as many as readers look past' => fn (): string => str_repeat("\0", 1000),
    ]);

    it('refuses what it cannot place', function (Closure $file): void {
        $pdf = $file();

        expect(HostilePdf::check($pdf))->toBe('pdf_unreadable')
            ->and(HostilePdf::count($pdf))->toBe('pdf_unreadable');
    })->with([
        'offsets from the first byte' => [function (): string {
            $file = new HostilePdf;
            $file->bytes = "\n\n".$file->bytes;

            return $file->object(1, HostilePdf::CATALOG)->object(2, HostilePdf::ONE_PAGE)->object(3, HostilePdf::PAGE)->end();
        }],
        'n01 offsets that hold from both' => [function (): string {
            // Behind 900 bytes: the table the last startxref reaches from the first byte lists one page, the table it
            // reaches from the marker lists forty.
            $before = 900;
            $file = new HostilePdf;
            $file->bytes = str_repeat(' ', $before).$file->bytes;
            $file->object(1, HostilePdf::CATALOG)->object(2, HostilePdf::ONE_PAGE)->object(3, HostilePdf::PAGE);
            $one = $file->listed;
            $file->object(1, HostilePdf::CATALOG)->object(2, HostilePdf::fortyPages())->pages(listed: true);
            $table = function (array $listed): string {
                $rows = '';
                foreach ($listed as $number => $offset) {
                    $rows .= "{$number} 1\n".sprintf('%010d 00000 n ', $offset)."\n";
                }

                return "xref\n{$rows}trailer\n<< /Size 90 /Root 1 0 R >>\n";
            };
            $at = strlen($file->bytes);

            return $file->bytes.str_pad($table($one), $before).$table(array_map(fn (int $offset): int => $offset - $before, $file->listed))
                ."startxref\n{$at}\n%%EOF\n";
        }],
        'a marker further in than readers look' => [fn (): string => str_repeat(' ', 1001).HostilePdf::onePage()->end()],
        'a half marker before the marker' => [fn (): string => "%PDF 1\n".HostilePdf::onePage()->end()],
        'an object before the marker' => [fn (): string => "2 0 obj\n".HostilePdf::onePage()->end()],
        'a dictionary before the marker' => [fn (): string => "<< /Root 80 0 R >>\n".HostilePdf::onePage()->end()],
    ]);
});

describe('no file up to the size cap takes 64 MB to check', function (): void {
    it('w04 counts the objects of all object streams of a file together', function (): void {
        $file = function (int $second): string {
            $pdf = HostilePdf::onePage();
            foreach ([60_000, $second] as $i => $count) {
                $header = implode(' ', array_map(fn (int $k): string => (100 + $i * 60_000 + $k).' '.(5 * $k), range(0, $count - 1))).' ';
                $pdf->object(70 + $i, HostilePdf::stream($header.str_repeat('<<>> ', $count), "/Type /ObjStm /N {$count} /First ".strlen($header), deflate: true));
            }

            return $pdf->end();
        };

        expect(HostilePdf::count($file(40_000)))->toBe(1)
            ->and(HostilePdf::count($file(40_001)))->toBe('pdf_unreadable');
    });

    it('refuses an object stream that does not say how many objects it holds', function (): void {
        $pdf = HostilePdf::onePage()->object(70, HostilePdf::stream('9 0 << /A 1 >>', '/Type /ObjStm /First 4', deflate: true))->end();

        expect(HostilePdf::check($pdf))->toBe('pdf_unreadable');
    });

    it('stays under it whatever the file piles up', function (Closure $file, int|string $answer): void {
        $pdf = $file();
        $size = strlen($pdf) / 1048576;
        [$got, $megabytes] = wp11kf2_measure($pdf);
        fwrite(STDERR, sprintf("\n%-60s %5.1f MB file %6.1f MB %s", test()->dataName(), $size, $megabytes, $got));

        expect($size)->toBeLessThan(10.0)
            ->and($got)->toBe($answer)
            ->and($megabytes)->toBeLessThan(64.0);
    })->with([
        'w04 nodes in many object streams' => [fn (): string => wp11kf2_packed('<</Kids[]>>', 4, 24_000), 1],
        'w04 catalogs in many object streams' => [fn (): string => wp11kf2_packed('<</Type/Catalog/Pages[1 1 1]>>', 4, 20_000), 1],
        'w04 both, 280,000 of them' => [fn (): string => wp11kf2_packed('<</Type/Catalog/Pages[1 1 1]/Kids[]>>', 4, 70_000), 'pdf_unreadable'],
        'object streams of one object each' => [fn (): string => wp11kf2_streams(60_000), 'pdf_unreadable'],
        'p05 plain nodes' => [fn (): string => wp11kf2_plain(200_000, '<</Kids[]>>'), 'pdf_unreadable'],
        'plain whole numbers' => [fn (): string => wp11kf2_plain(130_000, '1'), 1],
        'as many plain objects as it takes' => [fn (): string => wp11kf2_plain(200_000, '[]'), 1],
        'one plain object more' => [fn (): string => wp11kf2_plain(200_001, '[]'), 'pdf_unreadable'],
        'p11 one object listed 300,000 times' => [function (): string {
            $file = HostilePdf::onePage();

            return $file->end(rows: str_repeat("1 1\n".sprintf('%010d 00000 n ', $file->listed[1])."\n", 300_000));
        }, 'pdf_unreadable'],
        'w05 a page tree that names 400,000 objects' => [function (): string {
            $file = (new HostilePdf)->object(1, HostilePdf::CATALOG)->object(3, HostilePdf::PAGE);
            $nodes = '';
            foreach (range(0, 124) as $node) {
                $nodes .= (100 + $node).' 0 R ';
                $file->object(100 + $node, '<</Kids['.implode(' ', array_map(fn (int $k): string => (1000 + 3200 * $node + $k).' 0 R', range(1, 3200))).']>>');
            }

            return $file->object(2, "<< /Kids [{$nodes}] /Count 1 >>")->end();
        }, 'pdf_unreadable'],
        'p12 two texts of 30 MB in object streams' => [function (): string {
            $file = HostilePdf::onePage();
            foreach ([70, 71] as $number) {
                $file->object($number, HostilePdf::stream((100 + $number).' 0 ('.str_repeat('a', 30 * 1048576).')', '/Type /ObjStm /N 1 /First 6', deflate: true));
            }

            return $file->end();
        }, 1],
        'a name of 30 MB in an object stream' => [fn (): string => HostilePdf::onePage()
            ->object(70, HostilePdf::stream('170 0 /'.str_repeat('a', 30 * 1048576), '/Type /ObjStm /N 1 /First 6', deflate: true))->end(), 1],
        'a word of 30 MB in an object stream' => [fn (): string => HostilePdf::onePage()
            ->object(70, HostilePdf::stream('170 0 '.str_repeat('a', 30 * 1048576), '/Type /ObjStm /N 1 /First 6', deflate: true))->end(), 'pdf_unreadable'],
        'a name of 7 MB in the file' => [fn (): string => HostilePdf::onePage()->object(5, '/'.str_repeat('a', 7 * 1048576))->end(), 1],
        'trailers with long lists' => [fn (): string => HostilePdf::onePage()->raw(str_repeat(
            "xref\n0 0\ntrailer\n<< /Root 1 0 R /ID [".str_repeat('10 ', 9_900)."] >>\n", 190))->end(), 'pdf_unreadable'],
        'trailers with many references' => [fn (): string => HostilePdf::onePage()->raw(implode('', array_map(
            fn (int $t): string => "xref\n0 0\ntrailer\n<<".implode('', array_map(fn (int $k): string => "/K{$k} 1 0 R", range(1, 2_400))).">>\n", range(1, 190))))->end(), 'pdf_unreadable'],
        'xref streams with 1,000,000 rows together' => [fn (): string => wp11kf2_rows(500_000), 1],
        'xref streams with two rows more' => [fn (): string => wp11kf2_rows(500_001), 'pdf_unreadable'],
        'rows that name 900,000 object streams' => [function (): string {
            $rows = '';
            foreach (range(1, 900_000) as $n) {
                $rows .= "\2".substr(pack('N', $n), 1);
            }
            $file = HostilePdf::onePage()->raw('%'.str_repeat('x', 1_900_100)."\n");

            return $file->object(80, HostilePdf::stream($rows, '/Type /XRef /Size 900000 /W [1 3 0] /Root 1 0 R', deflate: true))->end();
        }, 'pdf_unreadable'],
        '600,000 times startxref' => [fn (): string => HostilePdf::onePage()->raw(str_repeat("startxref 0\n", 600_000))->end(), 'pdf_unreadable'],
    ]);
});

/** One page, and $streams object streams of $count times $value each. */
function wp11kf2_packed(string $value, int $streams, int $count): string
{
    $file = HostilePdf::onePage();
    for ($i = 0; $i < $streams; $i++) {
        $header = '';
        for ($k = 0; $k < $count; $k++) {
            $header .= (1000 + $i * $count + $k).' '.($k * strlen($value)).' ';
        }
        $file->object(70 + $i, HostilePdf::stream($header.str_repeat($value, $count), "/Type /ObjStm /N {$count} /First ".strlen($header), deflate: true));
    }

    return $file->end();
}

/** One page, and two xref streams of $rows free rows each. */
function wp11kf2_rows(int $rows): string
{
    $file = HostilePdf::onePage()->raw('%'.str_repeat('x', 2 * $rows)."\n");
    foreach ([80, 81] as $number) {
        $file->object($number, HostilePdf::stream(str_repeat("\0\0", $rows), "/Type /XRef /Size {$rows} /W [1 1 0] /Root 1 0 R", deflate: true));
    }

    return $file->end();
}

/** One page, and $count object streams of one object each. */
function wp11kf2_streams(int $count): string
{
    $file = HostilePdf::onePage();
    $bytes = '';
    for ($i = 0; $i < $count; $i++) {
        $n = 100 + $i;
        $bytes .= "{$n} 0 obj<</Type/ObjStm/N 1/First 4/Length 15>>stream\n9 0 <</Kids[]>>\nendstream endobj\n";
    }

    return $file->raw($bytes)->end();
}

/** One page, and $count plain objects of one value. */
function wp11kf2_plain(int $count, string $value): string
{
    $bytes = '';
    for ($i = 0; $i < $count - 3; $i++) {
        $bytes .= (100 + $i)." 0 obj {$value} endobj\n";
    }

    return HostilePdf::onePage()->raw($bytes)->end();
}
