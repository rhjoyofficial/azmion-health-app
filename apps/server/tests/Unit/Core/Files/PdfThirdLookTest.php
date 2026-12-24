<?php

declare(strict_types=1);

use App\Core\Files\FileRefused;
use App\Core\Files\PdfPageCount;
use App\Core\Files\PdfPicture;
use App\Core\Files\PdfTokens;
use Tests\Support\HostilePdf;

/*
 * What the review of round 4 found in the PDF check (plan-WP-11 R13): lists that a file could make slow by the numbers it
 * gives its objects, stream data that readers start elsewhere than we did, and photos that cost far more to check than they
 * are large. Every file is written here, none is stored.
 */

/** Processor seconds of this process: what other programs on the PC do meanwhile is not in it. */
function wp11r4_cpu(): float
{
    $used = getrusage();
    assert($used !== false);

    return $used['ru_utime.tv_sec'] + $used['ru_stime.tv_sec'] + ($used['ru_utime.tv_usec'] + $used['ru_stime.tv_usec']) / 1e6;
}

/**
 * One page, and an object stream with no filter that holds object 6, which the file opens with. To a reader whose data
 * starts right behind the word "stream" object 6 is a text. $gap stands there, and to a reader that goes to the next line
 * first everything lies that much further on: object 6 is a script.
 */
function wp11r4_shifted(string $gap): string
{
    $skip = strlen($gap);
    $data = str_pad('6 0', 12 - $skip).str_repeat('(', $skip).'<</S/JavaScript/JS(app.alert(1))>> 0 0 0 0 '.str_repeat(')', $skip).'  ';

    return (new HostilePdf)->object(1, '<< /Type /Catalog /Pages 2 0 R /OpenAction 6 0 R >>')
        ->object(2, HostilePdf::ONE_PAGE)->object(3, HostilePdf::PAGE)
        ->object(5, '<< /Type /ObjStm /N 1 /First 12 /Length '.strlen($data)." >>\nstream{$gap}{$data}endstream")
        ->endWithStream([6 => [2, 5, 0]]);
}

/** One page, and a stream of page content behind the word "stream" and $gap. */
function wp11r4_content(string $gap, bool $deflate = false): string
{
    $data = $deflate ? (string) gzcompress('BT ET') : 'BT ET';

    return HostilePdf::onePage()
        ->object(5, '<< /Length '.strlen($data).($deflate ? ' /Filter /FlateDecode' : '')." >>\nstream{$gap}{$data}\nendstream")->end();
}

/** Is a photo of 40 x 30 whose data holds this refused? */
function wp11r4_refusesPhoto(string $data): bool
{
    $picture = new PdfPicture(['Width' => ['40'], 'Height' => ['30']], 'DCTDecode', false);
    try {
        $picture->read(HostilePdf::jpeg(40, 30).$data);
        $picture->finish([]);
    } catch (FileRefused) {
        return true;
    }

    return false;
}

describe('the numbers of objects cannot make a list slow', function (): void {
    it('counts a page tree in time that grows with its pages, not with their square', function (): void {
        $seconds = function (int $pages): float {
            $kids = '';
            $facts = [];
            for ($number = 3; $number < $pages + 3; $number++) {
                $key = PdfTokens::objectKey($number, 0);
                $kids .= pack('J', $key);
                $facts[$key] = PdfPageCount::PAGE;
            }
            $root = PdfTokens::objectKey(2, 0);
            $facts[$root] = [false, $kids, 1];
            $best = INF;
            for ($try = 0; $try < 3; $try++) {
                $started = wp11r4_cpu();
                expect(PdfPageCount::total($root, $facts, 0))->toBe($pages);
                $best = min($best, wp11r4_cpu() - $started);
            }

            return $best;
        };

        // About 4 when it grows with the pages, about 16 when with their square; below 20 ms the clock says little.
        expect($seconds(40_000) / max($seconds(10_000), 0.02))->toBeLessThan(8.0);
    });

    it('takes numbers up to the highest the file format has, and refuses one more', function (Closure $file): void {
        expect(HostilePdf::check($file(8_388_607)))->toBeNull()
            ->and(HostilePdf::count($file(8_388_607)))->toBe(1)
            ->and(HostilePdf::check($file(8_388_608)))->toBe('pdf_unreadable')
            ->and(HostilePdf::count($file(8_388_608)))->toBe('pdf_unreadable');
    })->with([
        'an object' => [fn (int $number): string => HostilePdf::onePage()->object($number, '<< /A 1 >>')->end()],
        'an object no xref lists' => [fn (int $number): string => HostilePdf::onePage()->object($number, '<< /A 1 >>', listed: false)->end()],
        'a row that calls an object free' => [fn (int $number): string => HostilePdf::onePage()->end(rows: "{$number} 1\n0000000000 00000 f \n")],
        'an object of an object stream' => [fn (int $number): string => HostilePdf::onePage()->object(70, HostilePdf::objectStream([$number => '<< /A 1 >>']))->end()],
        'the length of a stream' => [fn (int $number): string => HostilePdf::onePage()->object($number, '5')
            ->object(5, "<< /Length {$number} 0 R >>\nstream\nBT ET\nendstream")->end()],
        'an object the trailer names' => [fn (int $number): string => HostilePdf::onePage()->object($number, '<< /A 1 >>')->end(" /Info {$number} 0 R")],
    ]);

    it('refuses at once a file whose numbers all fall in one place of a list', function (Closure $file): void {
        $pdf = $file();
        $started = wp11r4_cpu();

        expect(HostilePdf::check($pdf))->toBe('pdf_unreadable')
            ->and(wp11r4_cpu() - $started)->toBeLessThan(2.0);
    })->with([
        'in an object stream' => [function (): string {
            $header = '';
            for ($n = 1; $n <= 60_000; $n++) {
                $header .= ($n << 16).' '.(2 * $n - 2).' ';
            }

            return HostilePdf::onePage()->object(5, HostilePdf::stream($header.str_repeat('0 ', 60_000),
                '/Type /ObjStm /N 60000 /First '.strlen($header), deflate: true))->end();
        }],
        'as the lengths of streams' => [function (): string {
            $streams = '';
            for ($n = 1; $n <= 90_000; $n++) {
                $streams .= '<</Length '.($n << 20)." 0 R>>stream\nendstream\n";
            }

            return HostilePdf::onePage()->raw($streams)->end();
        }],
    ]);
});

describe('stream data starts where readers start it', function (): void {
    it('refuses a script that only a reader sees that goes to the next line first', function (string $gap): void {
        // Shown on 24 December 2026: pdf.js 6.5.438 runs into the script with both, MuPDF 1.28.2 with the space.
        expect(HostilePdf::check(wp11r4_shifted($gap)))->toBe('pdf_unreadable')
            ->and(HostilePdf::count(wp11r4_shifted($gap)))->toBe('pdf_unreadable');
    })->with(['a space' => " \n", 'a tab' => "\t\n"]);

    it('passes over spaces before the line end, as every reader does', function (string $gap, bool $deflate): void {
        expect(HostilePdf::check(wp11r4_content($gap, $deflate)))->toBeNull()
            ->and(HostilePdf::count(wp11r4_content($gap, $deflate)))->toBe(1);
    })->with(['LF' => "\n", 'CRLF' => "\r\n", 'CR' => "\r", 'a space' => " \n", 'two spaces, CRLF' => "  \r\n"])->with(['plain' => false, 'Flate' => true]);

    it('refuses data that starts on the line of the word', function (string $gap): void {
        expect(HostilePdf::check(wp11r4_content($gap)))->toBe('pdf_unreadable');
    })->with(['a space alone' => ' ', 'a tab' => "\t", 'a tab and a line end' => "\t\n", 'a NUL and a line end' => "\0\n", 'a comment' => "%\n"]);

    it('gives one answer wherever a read cuts the word and its line end', function (string $gap, ?string $answer): void {
        // Reads are 64 KB: the word starts so near the end of the first one that each of its bytes is once the last.
        $file = fn (int $fill): string => HostilePdf::onePage()->object(4, '%'.str_repeat('x', $fill)."\n<</Length 5>>stream{$gap}BT ET\nendstream")->end();
        $at = (int) strpos($file(0), 'stream');
        $answers = [];
        for ($shift = 0; $shift <= strlen($gap) + 7; $shift++) {
            $answers[] = HostilePdf::check($file(65536 - $at - $shift));
        }

        expect(array_values(array_unique($answers)))->toBe([$answer]);
    })->with(['spaces and CRLF' => ["  \r\n", null], 'a space and LF' => [" \n", null], 'a tab' => ["\t\n", 'pdf_unreadable']]);
});

/** One page, and an xref stream whose rows a predictor wrote; $dictionary says how it is filtered. */
function wp11r4_predicted(string $dictionary, bool $deflate = true): string
{
    $file = HostilePdf::onePage();
    $at = strlen($file->bytes);
    $rows = '';
    foreach ([1, 2, 3] as $number) {
        $rows .= "\0\1".pack('Nn', $file->listed[$number], 0);
    }
    $rows .= "\0\1".pack('Nn', $at, 0);
    $data = $deflate ? (string) gzcompress($rows) : $rows;

    return $file->bytes."80 0 obj\n<< /Type /XRef /Size 81 /Index [1 3 80 1] /W [1 4 2] /Root 1 0 R {$dictionary} /Length ".strlen($data)
        ." >>\nstream\n{$data}\nendstream\nendobj\nstartxref\n{$at}\n%%EOF\n";
}

describe('the rows of an xref stream are read as readers read them', function (): void {
    it('takes parameters that stand as the filter does', function (string $dictionary): void {
        expect(HostilePdf::count(wp11r4_predicted($dictionary)))->toBe(1);
    })->with([
        'one and one' => '/Filter /FlateDecode /DecodeParms << /Predictor 15 /Columns 7 >>',
        'a list and a list' => '/Filter [ /FlateDecode ] /DecodeParms [ << /Predictor 15 /Columns 7 >> ]',
        'the short key' => '/Filter /FlateDecode /DP << /Predictor 15 /Columns 7 >>',
    ]);

    it('refuses parameters readers leave out: they saw 40 pages where we counted one', function (string $dictionary, bool $deflate): void {
        // Shown on 24 December 2026 with pdf.js 6.5.438 and MuPDF 1.28.2, by a file whose rows make sense both ways.
        expect(HostilePdf::check(wp11r4_predicted($dictionary, $deflate)))->toBe('pdf_unreadable');
    })->with([
        'a list beside one filter' => ['/Filter /FlateDecode /DecodeParms [ << /Predictor 15 /Columns 7 >> ]', true],
        'one beside a list of filters' => ['/Filter [ /FlateDecode ] /DecodeParms << /Predictor 15 /Columns 7 >>', true],
        'under both keys' => ['/Filter /FlateDecode /DP << /Predictor 1 >> /DecodeParms << /Predictor 15 /Columns 7 >>', true],
        'without a filter' => ['/DecodeParms << /Predictor 15 /Columns 7 >>', false],
    ]);
});

describe('a photo costs what its size is worth', function (): void {
    it('takes 100 later heights, and refuses one more', function (): void {
        expect(wp11r4_refusesPhoto('data'.str_repeat("\xFF\xDC\0\4\0\x1E", 100)."\xFF\xD9"))->toBeFalse()
            ->and(wp11r4_refusesPhoto('data'.str_repeat("\xFF\xDC\0\4\0\x1E", 101)."\xFF\xD9"))->toBeTrue();
    });

    it('refuses a photo full of places that look like a size, without a copy of each', function (): void {
        // Behind the filling after camera data the viewer cannot be followed, so every such place is looked at.
        $photo = "\xFF\xD8\xFF\xE1\0\x06Exif\xFF".substr(HostilePdf::jpeg(), 2).str_repeat("\xFF\xC0", 524_288);
        $stream = HostilePdf::open(HostilePdf::onePage()->object(5, HostilePdf::stream((string) gzcompress($photo, 9),
            '/Subtype /Image /Width 8 /Height 8 /Filter [ /FlateDecode /DCTDecode ]'))->end());
        unset($photo);
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        try {
            $answer = PdfPageCount::of($stream);
        } catch (FileRefused $refused) {
            $answer = $refused->reason;
        }

        expect($answer)->toBe('pdf_unreadable')
            ->and((memory_get_peak_usage() - $before) / 1048576)->toBeLessThan(32.0);
    });
});

describe('a picture that does not say it is one, as a soft mask may do', function (): void {
    it('may not say a size the viewer cannot draw', function (string $dictionary, string $answer): void {
        $pdf = HostilePdf::onePage()->object(6, '/Image')->object(5, HostilePdf::stream('x', "{$dictionary} /BitsPerComponent 8", deflate: true))->end();

        expect(HostilePdf::check($pdf))->toBe($answer)
            ->and(HostilePdf::count($pdf))->toBe($answer);
    })->with([
        'too many pixels' => ['/Width 60000 /Height 60000 /ColorSpace /DeviceGray', 'pdf_picture_too_large'],
        'a kind by reference' => ['/Subtype 6 0 R /Width 60000 /Height 60000', 'pdf_picture_too_large'],
        'short keys' => ['/W 60000 /H 60000 /CS /DeviceGray', 'pdf_unreadable'],
        'a short key beside the long one' => ['/Width 8 /W 60000 /Height 60000', 'pdf_unreadable'],
        'a size by reference' => ['/Width 7 0 R /Height 8', 'pdf_unreadable'],
    ]);

    it('passes with an honest size', function (string $dictionary): void {
        $pdf = HostilePdf::onePage()->object(5, HostilePdf::stream(str_repeat('x', 64), $dictionary, deflate: true))->end();

        expect(HostilePdf::check($pdf))->toBeNull();
    })->with([
        'a soft mask' => '/Width 8 /Height 8 /ColorSpace /DeviceGray /BitsPerComponent 8',
        'a halftone' => '/Type /Halftone /HalftoneType 6 /Width 8 /Height 8',
        'an empty one' => '/Width 0 /Height 0',
        'only a width' => '/Width 8',
    ]);
});
