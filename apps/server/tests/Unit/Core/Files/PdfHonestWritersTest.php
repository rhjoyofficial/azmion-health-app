<?php

declare(strict_types=1);

use App\Core\Files\FileRefused;
use App\Core\Files\PdfActiveContent;
use Tests\Support\HostilePdf;

/*
 * What FPDF, LaTeX, Ghostscript and ReportLab write in honest files (plan-WP-11 R13, third look at the PDF check): an open
 * action that only goes to a page, the length of a page's content kept in an object stream, page content behind other
 * filters. Beside each thing that opens stands what must stay refused. Every file is written here, none is stored.
 */

/**
 * One page whose catalog has this /OpenAction. $plain are further objects of the file, $packed the ones object stream 70
 * holds; every one of them is listed by the xref stream unless its number is in $unlisted.
 *
 * @param  array<int, string>  $plain
 * @param  array<int, string>  $packed
 * @param  list<int>  $unlisted
 */
function wp11kf3_opens(string $action, array $plain = [], array $packed = [], array $unlisted = [], bool $catalogPacked = false): string
{
    $catalog = "<< /Type /Catalog /Pages 2 0 R /OpenAction {$action} >>";
    $file = new HostilePdf;
    if ($catalogPacked) {
        $packed = [1 => $catalog] + $packed;
    } else {
        $file->object(1, $catalog);
    }
    $file->object(2, HostilePdf::ONE_PAGE)->object(3, HostilePdf::PAGE);
    foreach ($plain as $number => $value) {
        $file->object($number, $value, listed: ! in_array($number, $unlisted, true));
    }

    return wp11kf3_packed($file, $packed);
}

/** @param  array<int, string>  $packed */
function wp11kf3_packed(HostilePdf $file, array $packed): string
{
    if ($packed === []) {
        return $file->end();
    }
    $rows = [];
    foreach (array_keys($packed) as $index => $number) {
        $rows[$number] = [2, 70, $index];
    }

    return $file->object(70, HostilePdf::objectStream($packed))->endWithStream($rows);
}

/** A stream of page content whose length is object 6. */
function wp11kf3_content(string $length = '6 0 R'): string
{
    return "<< /Length {$length} >>\nstream\nBT ET\nendstream";
}

/** A Flate stream with this dictionary and these bytes, its length written as given. */
function wp11kf3_stream(string $dictionary, string $data, ?string $length = null): string
{
    return "<< {$dictionary} /Length ".($length ?? (string) strlen($data))." >>\nstream\n{$data}\nendstream";
}

describe('an open action may go to a place in the file, and do nothing else', function (): void {
    it('takes one that only goes to a page', function (string $pdf): void {
        expect(HostilePdf::count($pdf))->toBe(1)
            ->and(HostilePdf::check($pdf))->toBeNull();
    })->with([
        'FPDF: a page and how to show it' => fn (): string => wp11kf3_opens('[3 0 R /FitH null]'),
        'a named place' => fn (): string => wp11kf3_opens('/Start'),
        'a place named by a text' => fn (): string => wp11kf3_opens('(start)'),
        'a place named by a hex text' => fn (): string => wp11kf3_opens('<7374>'),
        'a go to action' => fn (): string => wp11kf3_opens('<< /Type /Action /S /GoTo /D [3 0 R /Fit] >>'),
        'a go to action with escapes' => fn (): string => wp11kf3_opens('<< /#53 /Go#54o /D (start) >>'),
        'LaTeX: the action is an object' => fn (): string => wp11kf3_opens('10 0 R', [10 => '<< /S /GoTo /D [3 0 R /Fit] >>']),
        'LaTeX: the action is in an object stream' => fn (): string => wp11kf3_opens('10 0 R', packed: [9 => '7', 10 => '<< /S /GoTo /D [3 0 R /Fit] >>', 11 => '(x)']),
        'LaTeX: so is the catalog' => fn (): string => wp11kf3_opens('10 0 R', packed: [10 => '<< /S /GoTo /D [3 0 R /Fit] >>'], catalogPacked: true),
        'the place is an object' => fn (): string => wp11kf3_opens('10 0 R', [10 => '[3 0 R /Fit]']),
        'the named place is an object' => fn (): string => wp11kf3_opens('10 0 R', [10 => '/Start']),
        'the text is an object' => fn (): string => wp11kf3_opens('10 0 R', [10 => '(start)']),
        'the place is in an object stream' => fn (): string => wp11kf3_opens('10 0 R', packed: [9 => '[<< /A 1 >>]', 10 => '[3 0 R /Fit]']),
        'two catalogs, both go to a page' => fn (): string => (new HostilePdf)->object(1, '<< /Type /Catalog /Pages 2 0 R /OpenAction [3 0 R /Fit] >>')
            ->object(2, HostilePdf::ONE_PAGE)->object(3, HostilePdf::PAGE)
            ->object(4, '<< /Type /Catalog /Pages 2 0 R /OpenAction 10 0 R >>')->object(10, '[3 0 R /Fit]')->end(),
    ]);

    it('refuses every other one as active content', function (string $pdf): void {
        expect(HostilePdf::count($pdf))->toBe('active_content');
    })->with([
        'a script after the go to' => fn (): string => wp11kf3_opens('<< /S /GoTo /D [3 0 R /Fit] /Next << /S /JavaScript /JS (x) >> >>'),
        'a go to with /Next to an object with a script' => fn (): string => wp11kf3_opens('10 0 R', [10 => '<< /S /GoTo /D [3 0 R /Fit] /Next 11 0 R >>', 11 => '<< /S /JavaScript /JS (x) >>']),
        'a go to with /Next to another go to' => fn (): string => wp11kf3_opens('<< /S /GoTo /D (a) /Next << /S /GoTo /D (b) >> >>'),
        'a /Next with escapes' => fn (): string => wp11kf3_opens('<< /S /GoTo /D (a) /N#65xt 11 0 R >>'),
        'a /Next in an object stream' => fn (): string => wp11kf3_opens('10 0 R', packed: [10 => '<< /S /GoTo /D (a) /Next 11 0 R >>']),
        'a web link' => fn (): string => wp11kf3_opens('<< /S /URI /URI (https://lab.example) >>'),
        'a named action: print' => fn (): string => wp11kf3_opens('<< /S /Named /N /Print >>'),
        'a named action as an object' => fn (): string => wp11kf3_opens('10 0 R', [10 => '<< /S /Named /N /Print >>']),
        'no /S' => fn (): string => wp11kf3_opens('<< /D [3 0 R /Fit] >>'),
        'no /D' => fn (): string => wp11kf3_opens('<< /S /GoTo >>'),
        '/S by reference' => fn (): string => wp11kf3_opens('<< /S 10 0 R /D (a) >>', [10 => '/GoTo']),
        '/S two times' => fn (): string => wp11kf3_opens('<< /S /GoTo /D (a) /S /Named >>'),
        '/D by reference' => fn (): string => wp11kf3_opens('<< /S /GoTo /D 10 0 R >>', [10 => '[3 0 R /Fit]']),
        '/D a dictionary' => fn (): string => wp11kf3_opens('<< /S /GoTo /D << /S /GoTo /D (a) >> >>'),
        'a place that holds a dictionary' => fn (): string => wp11kf3_opens('[3 0 R << /S /Named /N /Print >>]'),
        'a place object that holds a dictionary' => fn (): string => wp11kf3_opens('10 0 R', [10 => '[3 0 R << /S /Named /N /Print >>]']),
        'a place in an object stream that holds a dictionary' => fn (): string => wp11kf3_opens('10 0 R', packed: [10 => '[3 0 R << /S /Named /N /Print >>]']),
        'a number' => fn (): string => wp11kf3_opens('5'),
        'null' => fn (): string => wp11kf3_opens('null'),
        'an object that is not there' => fn (): string => wp11kf3_opens('10 0 R'),
        'an object that is a page' => fn (): string => wp11kf3_opens('3 0 R'),
        'an object that names the next: a chain' => fn (): string => wp11kf3_opens('10 0 R', [10 => '11 0 R', 11 => '[3 0 R /Fit]']),
        'a chain in an object stream' => fn (): string => wp11kf3_opens('10 0 R', packed: [10 => '11 0 R', 11 => '[3 0 R /Fit]']),
        'an object that names itself' => fn (): string => wp11kf3_opens('10 0 R', [10 => '10 0 R']),
        'an object of two values' => fn (): string => wp11kf3_opens('10 0 R', [10 => '(a) << /S /Named /N /Print >>']),
        'an object of two values, the first one prints' => fn (): string => wp11kf3_opens('10 0 R', [10 => '<< /S /Named /N /Print >> (a)']),
        'the catalog and what it names are in an object stream' => fn (): string => wp11kf3_opens('10 0 R', packed: [10 => '<< /S /Named /N /Print >>'], catalogPacked: true),
        'another generation' => fn (): string => wp11kf3_opens('10 1 R', [10 => '[3 0 R /Fit]']),
        'the object is a stream' => fn (): string => wp11kf3_opens('10 0 R', [10 => HostilePdf::stream('BT ET', '/S /GoTo /D (a)')]),
        'an object no xref lists' => fn (): string => wp11kf3_opens('10 0 R', [10 => '[3 0 R /Fit]'], unlisted: [10]),
        'two versions of the object, the listed one is harmless' => fn (): string => (new HostilePdf)
            ->object(1, '<< /Type /Catalog /Pages 2 0 R /OpenAction 10 0 R >>')->object(2, HostilePdf::ONE_PAGE)->object(3, HostilePdf::PAGE)
            ->object(10, '[3 0 R /Fit]')->object(10, '<< /S /Named /N /Print >>', listed: false)->end(),
        'two versions with another generation' => fn (): string => (new HostilePdf)
            ->object(1, '<< /Type /Catalog /Pages 2 0 R /OpenAction 10 0 R >>')->object(2, HostilePdf::ONE_PAGE)->object(3, HostilePdf::PAGE)
            ->object(10, '[3 0 R /Fit]')->object(10, '<< /S /Named /N /Print >>', listed: false, header: '10 1 obj')->end(),
        'one version in the file, one in an object stream' => fn (): string => (new HostilePdf)
            ->object(1, '<< /Type /Catalog /Pages 2 0 R /OpenAction 10 0 R >>')->object(2, HostilePdf::ONE_PAGE)->object(3, HostilePdf::PAGE)
            ->object(70, HostilePdf::objectStream([10 => '<< /S /Named /N /Print >>']))->object(10, '[3 0 R /Fit]')->end(),
        'two catalogs, the one no xref lists prints' => fn (): string => (new HostilePdf)
            ->object(1, '<< /Type /Catalog /Pages 2 0 R /OpenAction [3 0 R /Fit] >>')->object(2, HostilePdf::ONE_PAGE)->object(3, HostilePdf::PAGE)
            ->object(1, '<< /Type /Catalog /Pages 2 0 R /OpenAction << /S /Named /N /Print >> >>', listed: false)->end(),
        'two in one catalog' => fn (): string => wp11kf3_opens('[3 0 R /Fit] /OpenAction << /S /Named /N /Print >>'),
        'one inside another dictionary' => fn (): string => wp11kf3_opens('[3 0 R /Fit] /Names << /OpenAction (a) >>'),
        'one in an array of dictionaries' => fn (): string => wp11kf3_opens('[3 0 R /Fit]', [10 => '[<< /OpenAction (a) >>]']),
        'the name as a value' => fn (): string => HostilePdf::onePage()->object(4, '<< /A /OpenAction >>')->end(),
        'the name alone' => fn (): string => HostilePdf::onePage()->object(4, '/OpenAction')->end(),
        'in a trailer' => fn (): string => HostilePdf::onePage()->end(' /OpenAction (a)'),
        'more objects than saved versions can bring' => function (): string {
            $file = HostilePdf::onePage();
            foreach (range(100, 200) as $number) {
                $file->object($number, '<< /OpenAction '.($number + 200).' 0 R >>')->object($number + 200, '(a)');
            }

            return $file->end();
        },
    ]);

    it('keeps additional actions refused, whatever they do', function (): void {
        expect(HostilePdf::count(HostilePdf::onePage()->object(4, '<< /AA << /O << /S /GoTo /D [3 0 R /Fit] >> >> >>')->end()))->toBe('active_content');
    });
});

describe('the length of a stream may be kept in an object stream', function (): void {
    it('takes it for page content, as Ghostscript writes it', function (): void {
        $flate = (string) gzcompress('BT ET');
        $file = HostilePdf::onePage()->object(5, wp11kf3_content())->object(7, wp11kf3_stream('/Filter /FlateDecode', $flate, '8 0 R'));
        $pdf = wp11kf3_packed($file, [6 => '5', 8 => (string) strlen($flate)]);

        expect(HostilePdf::check($pdf))->toBeNull()
            ->and(HostilePdf::count($pdf))->toBe(1);
    });

    it('refuses one that does not end where the stream ends, or is no plain number', function (string $pdf): void {
        expect(HostilePdf::check($pdf))->toBe('pdf_unreadable')
            ->and(HostilePdf::count($pdf))->toBe('pdf_unreadable');
    })->with([
        'too short' => fn (): string => wp11kf3_packed(HostilePdf::onePage()->object(5, wp11kf3_content()), [6 => '2']),
        'too long' => fn (): string => wp11kf3_packed(HostilePdf::onePage()->object(5, wp11kf3_content()), [6 => '50']),
        'the slot of another number' => fn (): string => HostilePdf::onePage()->object(5, wp11kf3_content())
            ->object(70, HostilePdf::objectStream([6 => '5', 9 => '2']))->endWithStream([6 => [2, 70, 1], 9 => [2, 70, 1]]),
        'an object stream that is not there' => fn (): string => HostilePdf::onePage()->object(5, wp11kf3_content())->endWithStream([6 => [2, 71, 0]]),
        'a stream that is no object stream' => fn (): string => HostilePdf::onePage()->object(5, wp11kf3_content())->endWithStream([6 => [2, 5, 0]]),
        'held but not listed' => fn (): string => HostilePdf::onePage()->object(5, wp11kf3_content())->object(70, HostilePdf::objectStream([6 => '5']))->end(),
        'another generation' => fn (): string => wp11kf3_packed(HostilePdf::onePage()->object(5, wp11kf3_content('6 1 R')), [6 => '5']),
        'a reference: a chain' => fn (): string => wp11kf3_packed(HostilePdf::onePage()->object(5, wp11kf3_content())->object(9, '5'), [6 => '9 0 R']),
        'itself: a loop' => fn (): string => wp11kf3_packed(HostilePdf::onePage()->object(5, wp11kf3_content()), [6 => '6 0 R']),
        'a real number' => fn (): string => wp11kf3_packed(HostilePdf::onePage()->object(5, wp11kf3_content()), [6 => '5.0']),
        'a text' => fn (): string => wp11kf3_packed(HostilePdf::onePage()->object(5, wp11kf3_content()), [6 => '(5)']),
        'more digits than a length has' => fn (): string => wp11kf3_packed(HostilePdf::onePage()->object(5, wp11kf3_content()), [6 => '00000000005']),
        'an older version in the file says something else' => function (): string {
            $file = HostilePdf::onePage()->object(5, wp11kf3_content())->object(6, '2');
            $first = $file->end();
            $file->bytes = $first;
            $at = strlen($first);
            $stream = HostilePdf::objectStream([6 => '5']);
            $file->raw("70 0 obj\n{$stream}\nendobj\n");
            $xref = strlen($file->bytes);
            $older = (int) preg_replace('/.*startxref\n(\d+)\n.*/s', '$1', $first);
            $rows = HostilePdf::xrefStream([6 => [2, 70, 0], 70 => [1, $at, 0], 80 => [1, $xref, 0]], "1 0 R /Prev {$older}");

            return $file->raw("80 0 obj\n{$rows}\nendobj\nstartxref\n{$xref}\n%%EOF\n")->bytes;
        },
    ]);

    it('refuses it for an object stream, whose length must be read before the stream', function (Closure $file): void {
        $pdf = $file();

        expect(HostilePdf::check($pdf))->toBe('pdf_unreadable')
            ->and(HostilePdf::count($pdf))->toBe('pdf_unreadable');
    })->with([
        'a loop: its own length' => [function (): string {
            $data = '6 0 20';

            return HostilePdf::onePage()->object(70, wp11kf3_stream('/Type /ObjStm /N 1 /First 4', str_pad($data, 20), '6 0 R'))
                ->endWithStream([6 => [2, 70, 0]]);
        }],
        'a loop: each holds the length of the other' => [fn (): string => HostilePdf::onePage()
            ->object(70, wp11kf3_stream('/Type /ObjStm /N 1 /First 4', '6 0 6', '7 0 R'))
            ->object(71, wp11kf3_stream('/Type /ObjStm /N 1 /First 4', '7 0 5', '6 0 R'))
            ->endWithStream([6 => [2, 70, 0], 7 => [2, 71, 0]])],
        'in another object stream' => [fn (): string => HostilePdf::onePage()
            ->object(70, wp11kf3_stream('/Type /ObjStm /N 1 /First 4', '6 0 5'))
            ->object(71, wp11kf3_stream('/Type /ObjStm /N 1 /First 4', '7 0 8', '6 0 R'))
            ->endWithStream([6 => [2, 70, 0], 7 => [2, 71, 0]])],
        'one length for page content and an object stream' => [fn (): string => HostilePdf::onePage()
            ->object(5, wp11kf3_content())
            ->object(70, wp11kf3_stream('/Type /ObjStm /N 1 /First 4', '6 0 5'))
            ->object(71, wp11kf3_stream('/Type /ObjStm /N 1 /First 4', '7 0 8', '6 0 R'))
            ->endWithStream([6 => [2, 70, 0], 7 => [2, 71, 0]])],
    ]);

    it('refuses it for an xref stream', function (): void {
        $file = HostilePdf::onePage()->object(70, HostilePdf::objectStream([6 => '91']));
        $pdf = (string) preg_replace('#(/Type /XRef .*?/Length )\d+#s', '${1}6 0 R', $file->endWithStream([6 => [2, 70, 0]]));

        expect($pdf)->toContain('/Length 6 0 R')
            ->and(HostilePdf::check($pdf))->toBe('pdf_unreadable');
    });
});

/** $bytes as ASCII85 text, five characters for four bytes, "z" for four zeros. */
function wp11kf3_text(string $bytes): string
{
    $text = '';
    foreach (str_split($bytes, 4) as $group) {
        $value = unpack('N', str_pad($group, 4, "\0"))[1];
        for ($digits = '', $i = 0; $i < 5; $i++) {
            $digits = chr($value % 85 + 33).$digits;
            $value = intdiv($value, 85);
        }
        $text .= $digits === '!!!!!' && strlen($group) === 4 ? 'z' : substr($digits, 0, strlen($group) + 1);
    }

    return $text;
}

/** Bytes that do not get smaller, the same in every run. */
function wp11kf3_noise(int $length): string
{
    for ($bytes = '', $i = 0; strlen($bytes) < $length; $i++) {
        $bytes .= md5((string) $i, true);
    }

    return substr($bytes, 0, $length);
}

/** Sound compressed data as whole groups of text, with something behind it: only the text itself can be wrong then. */
function wp11kf3_sound(string $behind): string
{
    return wp11kf3_text(str_pad((string) gzcompress('BT ET'), 16, "\0")).$behind;
}

function wp11kf3_filtered(string $filter, string $data, string $more = ''): string
{
    return HostilePdf::onePage()->object(5, HostilePdf::stream($data, trim("/Filter {$filter} {$more}")))->end();
}

describe('the filters of page content: the viewer decodes it, so what it grows to is counted here', function (): void {
    it('takes what honest programs write', function (string $filter, string $data, string $more = ''): void {
        $pdf = wp11kf3_filtered($filter, $data, $more);

        expect(HostilePdf::check($pdf))->toBeNull()
            ->and(HostilePdf::count($pdf))->toBe(1);
    })->with([
        'ReportLab: text over Flate' => fn (): array => ['[ /ASCII85Decode /FlateDecode ]', wp11kf3_text((string) gzcompress('BT (abc) Tj ET')).'~>'],
        'in lines, with zeros' => fn (): array => ['[/A85 /Fl]', chunk_split(wp11kf3_text((string) gzcompress(wp11kf3_noise(3000)."\0\0\0\0\0\0\0\0\0\0\0\0", 0)), 70, "\r\n").'~>'],
        'longer than one piece of the file' => fn (): array => ['[ /ASCII85Decode /FlateDecode ]', wp11kf3_text((string) gzcompress(wp11kf3_noise(200_000))).'~>'],
        'something harmless behind the compressed data' => fn (): array => ['[ /ASCII85Decode /FlateDecode ]', wp11kf3_sound("!!~>\n")],
        'no end mark' => fn (): array => ['[ /ASCII85Decode /FlateDecode ]', wp11kf3_text((string) gzcompress('BT ET'))],
        'hex over Flate' => fn (): array => ['[ /ASCIIHexDecode /FlateDecode ]', bin2hex((string) gzcompress('BT ET')).'>'],
        'hex over Flate, the last digit left out' => fn (): array => ['[ /AHx /FlateDecode ]', strtoupper(bin2hex((string) gzcompress('BT ET'))).'0>'],
        'hex over Flate, with every kind of white space' => fn (): array => ['[ /AHx /FlateDecode ]', implode(" \t\r\n\f\0", str_split(bin2hex((string) gzcompress('BT ET')), 5)).'>'],
        'text alone' => ['/ASCII85Decode', '6<#\'~>'],
        'hex alone' => ['/ASCIIHexDecode', '4254>'],
        'ImageMagick: run lengths' => ['[ /RunLengthDecode ]', "\x01ab\x80"],
        'ReportLab: a picture as text' => fn (): array => ['[ /ASCII85Decode /DCTDecode ]', wp11kf3_text(HostilePdf::jpeg()).'~>', '/Subtype /Image /Width 8 /Height 8'],
        'a picture as text over Flate' => fn (): array => ['[ /ASCII85Decode /FlateDecode ]', wp11kf3_text((string) gzcompress(str_repeat('a', 64))).'~>', '/Subtype /Image /Width 8 /Height 8 /BitsPerComponent 8 /ColorSpace /DeviceGray'],
        'a photo in Flate' => fn (): array => ['[ /FlateDecode /DCTDecode ]', (string) gzcompress(HostilePdf::jpeg()), '/Subtype /Image /Width 8 /Height 8'],
        'a picture in LZW' => ['/LZWDecode', "\x80\x0B\x60\x50\x22\x0C\x0C\x85\x01", '/Subtype /Image /Width 8 /Height 8 /BitsPerComponent 8 /ColorSpace /DeviceGray'],
    ]);

    it('refuses what can grow without a count', function (string $filter, string $data, string $more = ''): void {
        $pdf = wp11kf3_filtered($filter, $data, $more);

        expect(HostilePdf::check($pdf))->toBe('pdf_unreadable')
            ->and(HostilePdf::count($pdf))->toBe('pdf_unreadable');
    })->with([
        'Flate in Flate' => fn (): array => ['[ /FlateDecode /FlateDecode ]', (string) gzcompress((string) gzcompress('BT ET'))],
        'Flate in Flate, one of them with a short name' => fn (): array => ['[ /Fl /Flate#44ecode ]', (string) gzcompress((string) gzcompress('BT ET'))],
        'Flate in Flate that says it is a picture' => fn (): array => ['[ /FlateDecode /FlateDecode ]', (string) gzcompress((string) gzcompress('BT ET')), '/Subtype /Image'],
        'run lengths in Flate' => fn (): array => ['[ /FlateDecode /RunLengthDecode ]', (string) gzcompress("\x01ab\x80")],
        'LZW in run lengths that says it is a picture' => ['[ /RL /LZW ]', "\x80", '/Subtype /Image'],
        'Flate in Flate as text' => fn (): array => ['[ /ASCII85Decode /FlateDecode /FlateDecode ]', wp11kf3_text((string) gzcompress((string) gzcompress('BT ET'))).'~>'],
        'LZW' => ['/LZWDecode', "\x80\x0B\x60"],
        'text in text' => ['[ /ASCIIHexDecode /ASCII85Decode ]', '7e3e>'],
        'a filter nobody knows' => ['/Other', 'x'],
        'text over Flate that grows past the limit' => fn (): array => ['[ /ASCII85Decode /FlateDecode ]', wp11kf3_text((string) gzcompress(str_repeat("\0", 33 * 1048576))).'~>'],
        'hex over Flate that grows past the limit' => fn (): array => ['[ /ASCIIHexDecode /FlateDecode ]', bin2hex((string) gzcompress(str_repeat("\0", 33 * 1048576))).'>'],
        'run lengths that can grow past the limit' => fn (): array => ['/RunLengthDecode', str_repeat("\x81a", 300_000)],
        'text that is no zlib data' => ['[ /ASCII85Decode /FlateDecode ]', '87cURD]i~>'],
        'text cut off' => fn (): array => ['[ /ASCII85Decode /FlateDecode ]', substr(wp11kf3_text((string) gzcompress('BT (abc) Tj ET')), 0, 12).'~>'],
        'a character that is no digit' => fn (): array => ['[ /ASCII85Decode /FlateDecode ]', wp11kf3_sound('!!v!!~>')],
        // White space by the PDF standard, but the viewer counts them as digits and gets other bytes than we would.
        'text with a form feed' => fn (): array => ['[ /ASCII85Decode /FlateDecode ]', substr_replace(wp11kf3_sound('~>'), "\f", 5, 0)],
        'text with a NUL' => fn (): array => ['[ /ASCII85Decode /FlateDecode ]', substr_replace(wp11kf3_sound('~>'), "\0", 5, 0)],
        'a group too large' => fn (): array => ['[ /ASCII85Decode /FlateDecode ]', wp11kf3_sound('uuuuu~>')],
        'one digit left over' => fn (): array => ['[ /ASCII85Decode /FlateDecode ]', wp11kf3_sound('!~>')],
        'more after the end mark' => fn (): array => ['[ /ASCII85Decode /FlateDecode ]', wp11kf3_sound('~>!!')],
        'a zero sign inside a group' => fn (): array => ['[ /ASCII85Decode /FlateDecode ]', wp11kf3_sound('!!z!!~>')],
        'hex with a letter that is none' => fn (): array => ['[ /ASCIIHexDecode /FlateDecode ]', bin2hex((string) gzcompress('BT ET')).'g0>'],
    ]);

    it('stops at the first piece that is no text, and keeps none of it', function (): void {
        $file = fopen('php://temp/maxmemory:1048576', 'r+b');
        fwrite($file, wp11kf3_filtered('[ /ASCII85Decode /FlateDecode ]', str_repeat('~', 6 * 1048576)));
        rewind($file);
        memory_reset_peak_usage();
        $before = memory_get_usage();

        expect(fn () => PdfActiveContent::pages($file))->toThrow(FileRefused::class)
            ->and((memory_get_peak_usage() - $before) / 1048576)->toBeLessThan(3.0);
    });

    it('still refuses them for an object stream and an xref stream', function (string $filter): void {
        $stream = HostilePdf::onePage()->object(5, HostilePdf::stream('6 0 (a)', "/Type /ObjStm /N 1 /First 4 /Filter {$filter}"))->end();
        $first = HostilePdf::onePage()->object(5, HostilePdf::stream('6 0 (a)', "/N 1 /First 4 /Filter {$filter}"))->end();
        $xref = str_replace('/Type /XRef', "/Type /XRef /Filter {$filter}", HostilePdf::onePage()->endWithStream([]));

        expect(HostilePdf::check($stream))->toBe('pdf_unreadable')
            ->and(HostilePdf::check($first))->toBe('pdf_unreadable')
            ->and(HostilePdf::check($xref))->toBe('pdf_unreadable');
    })->with(['[ /ASCII85Decode /FlateDecode ]', '/LZWDecode', '/RunLengthDecode', '[ /FlateDecode /FlateDecode ]', '/DCTDecode']);

    it('still searches the raw bytes for objects a rebuilding reader would find', function (): void {
        $pdf = HostilePdf::onePage()->object(5, HostilePdf::stream("x\n9 0 obj << /A 1 >> endobj", '/Filter /ASCII85Decode'))->end();

        expect(HostilePdf::check($pdf))->toBe('pdf_unreadable');
    });

    it('still refuses a filter by reference, and one Flate stream that is broken', function (string $filter): void {
        expect(HostilePdf::check(HostilePdf::onePage()->object(5, HostilePdf::stream('not zlib', "/Filter {$filter}"))->end()))->toBe('pdf_unreadable');
    })->with(['9 0 R', '[ 9 0 R /FlateDecode ]', '/FlateDecode', '[ /FlateDecode ]']);
});

describe('an xref section only some readers start from', function (): void {
    it('n03 refuses /XRefStm in an xref stream', function (): void {
        $file = HostilePdf::onePage();
        $at = strlen($file->bytes);
        $second = HostilePdf::xrefStream([81 => [1, $at, 0]]);
        $file->raw("81 0 obj\n{$second}\nendobj\n");
        $xref = strlen($file->bytes);
        $rows = fn (string $extra): string => HostilePdf::xrefStream([80 => [1, $xref, 0]] + $file->rows(), "1 0 R{$extra}");
        $end = fn (string $extra): string => "{$file->bytes}80 0 obj\n{$rows($extra)}\nendobj\nstartxref\n{$xref}\n%%EOF\n";

        expect(HostilePdf::check($end('')))->toBeNull()
            ->and(HostilePdf::check($end(" /XRefStm {$at}")))->toBe('pdf_unreadable');
    });

    it('n02 refuses a linearized file whose first section is on no chain, and takes a sound one', function (): void {
        $file = function (bool $linked, string $linearized): string {
            $file = new HostilePdf;
            $file->object(90, "<< /{$linearized} 1 >>");
            $first = strlen($file->bytes);
            $file->raw("xref\n90 1\n".sprintf('%010d 00000 n ', $file->listed[90])."\ntrailer\n<< /Size 91 /Root 1 0 R >>\nstartxref\n0\n%%EOF\n")
                ->object(1, HostilePdf::CATALOG)->object(2, HostilePdf::ONE_PAGE)->object(3, HostilePdf::PAGE);

            return $file->end($linked ? " /Prev {$first}" : '');
        };

        expect(HostilePdf::check($file(true, 'Linearized')))->toBeNull()
            ->and(HostilePdf::check($file(false, 'Linearized')))->toBe('pdf_unreadable')
            ->and(HostilePdf::check($file(false, 'Line#61rized')))->toBe('pdf_unreadable')
            ->and(HostilePdf::check($file(false, 'Other')))->toBeNull();
    });
});
