<?php

declare(strict_types=1);

use Tests\Support\HostilePdf;

/*
 * One stream, two labels (plan-WP-11 R13). The viewer draws a picture because of its /Subtype, and any stream named as a mask,
 * and never asks for /Type: a stream that calls itself an object stream or an xref stream must not be a picture as well.
 * Every file is written here, none is stored.
 */

/**
 * One page that draws a stream of $kind (object 7, or 80 for the xref stream) with $extra in its dictionary, or an honest
 * picture of 8 x 8 that names this stream as its mask.
 */
function wp11r4_labelled(string $kind, string $use, string $extra): string
{
    $number = $kind === 'xref' ? 80 : 7;
    $drawn = $use === 'direct' ? $number : 5;
    $mask = $use === 'direct' ? '' : "/{$use} {$number} 0 R";
    $stream = match ($kind) {
        'objstm' => HostilePdf::objectStream([60 => '<< /A 1 >>']),
        'first' => str_replace('/Type /ObjStm ', '', HostilePdf::objectStream([60 => '<< /A 1 >>'])),
        default => HostilePdf::stream(str_repeat('x', 64), '', deflate: true),
    };
    $picture = "<< {$extra} /ColorSpace /DeviceGray /BitsPerComponent 8 ".($use === 'Mask' ? '/ImageMask true ' : '');
    $file = (new HostilePdf)->object(1, HostilePdf::CATALOG)->object(2, HostilePdf::ONE_PAGE)
        ->object(3, "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /XObject << /P {$drawn} 0 R >> >> >>")
        ->object(4, HostilePdf::stream('/P Do'))
        ->object(5, HostilePdf::stream(str_repeat('x', 64), "/Subtype /Image /Width 8 /Height 8 /ColorSpace /DeviceGray /BitsPerComponent 8 {$mask}", deflate: true));
    if ($kind !== 'xref') {
        return $file->object(7, substr_replace($stream, $extra === '' ? '<<' : $picture, 0, 2))->endWithStream([]);
    }

    return $extra === '' ? $file->endWithStream([]) : str_replace('<< /Type /XRef ', "{$picture} /Type /XRef ", $file->endWithStream([]));
}

$kinds = ['an object stream' => 'objstm', 'only /First' => 'first', 'an xref stream' => 'xref'];

describe('a stream that holds objects is no picture', function () use ($kinds): void {
    it('is refused with the size of one', function (string $kind, string $use, string $extra): void {
        // Shown on 24 December 2026 with pdf.js 6.5.438: as a mask, 30000 x 30000 made it ask for 3,600 MB at once.
        expect(HostilePdf::check(wp11r4_labelled($kind, $use, $extra)))->toBe('pdf_unreadable')
            ->and(HostilePdf::count(wp11r4_labelled($kind, $use, $extra)))->toBe('pdf_unreadable');
    })->with($kinds)->with(['direct', 'SMask', 'Mask'])->with([
        'a picture too large to draw' => '/Subtype /Image /Width 30000 /Height 30000',
        'the size alone' => '/Width 30000 /Height 30000',
        'a picture of an honest size' => '/Subtype /Image /Width 8 /Height 8',
        // The other side is then the one of the picture that has the mask.
        'a width alone' => '/Width 100000000',
        'a height alone' => '/Height 100000000',
        'the short height' => '/H 100000000',
        'a picture without a size' => '/Subtype /Image',
        'a size by reference' => '/Width 2 0 R /Height 2 0 R',
    ]);

    it('is refused with the short keys of a picture', function (string $kind, string $use, string $extra): void {
        expect(HostilePdf::check(wp11r4_labelled($kind, $use, $extra)))->toBe('pdf_unreadable');
    })->with(['an object stream' => 'objstm', 'only /First' => 'first'])->with(['direct', 'SMask', 'Mask'])->with([
        'both' => '/W 30000 /H 30000',
        'a width' => '/W 100000000',
        'beside the long ones' => '/Subtype /Image /Width 8 /Height 8 /W 30000 /H 30000',
    ]);

    it('is refused for its script first', function (string $kind): void {
        $stream = str_replace('/Type /ObjStm', "{$kind} /Subtype /Image /Width 30000 /Height 30000", HostilePdf::objectStream([60 => '<< /S /JavaScript >>']));

        expect(HostilePdf::check(HostilePdf::onePage()->object(7, $stream)->endWithStream([])))->toBe('active_content');
    })->with(['an object stream' => '/Type /ObjStm', 'only /First' => '']);

    it('passes as what it is, also as a mask, which then has the size of its picture', function (string $kind, string $use): void {
        // An xref stream always has /W, a list of widths: to the viewer that is no width.
        expect(HostilePdf::count(wp11r4_labelled($kind, $use, '')))->toBe(1);
    })->with($kinds)->with(['direct', 'SMask', 'Mask']);
});

describe('one side of a picture alone', function (): void {
    it('is refused: a mask then takes the other side from the picture that has it', function (string $use, string $extra): void {
        // Shown on 24 December 2026 with pdf.js 6.5.438: beside a picture of 8 x 8 it asked for 3,200 MB at once.
        expect(HostilePdf::check(wp11r4_labelled('plain', $use, $extra)))->toBe('pdf_unreadable')
            ->and(HostilePdf::count(wp11r4_labelled('plain', $use, $extra)))->toBe('pdf_unreadable');
    })->with(['SMask', 'Mask'])->with([
        'a width' => '/Width 100000000',
        'a height' => '/Height 100000000',
        'a small one, beside a picture that may be long' => '/Width 8',
        'the short width' => '/W 100000000',
        'the short height' => '/H 100000000',
    ]);

    it('is no matter to a mask with both, or with none', function (string $use, string $extra): void {
        expect(HostilePdf::count(wp11r4_labelled('plain', $use, $extra)))->toBe(1);
    })->with(['SMask', 'Mask'])->with(['both' => '/Width 8 /Height 8', 'none' => '/Decode [0 1]']);
});
