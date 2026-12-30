<?php

declare(strict_types=1);

use App\Core\Documents\PrintPage;
use App\Core\Documents\QrDrawing;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;

/* A QR code as one shape (plan-WP-17 decisions 27 and 32): it must hold the same squares as the library's own table. */

it('draws exactly the squares of the code, with four empty ones around', function (): void {
    $text = 'https://dorodi.example/bn/rx/ABCDEFGHJKMNPQRSTVWXYZ2345/1';
    $squares = Encoder::encode($text, ErrorCorrectionLevel::M())->getMatrix();
    $drawing = QrDrawing::of($text);

    $black = [];
    preg_match_all('/M(\d+) (\d+)h(\d+)v1h-(\d+)z/', $drawing->path, $runs, PREG_SET_ORDER);
    expect(implode('', array_column($runs, 0)))->toBe($drawing->path);
    foreach ($runs as [, $x, $y, $long, $back]) {
        expect($back)->toBe($long);
        for ($i = 0; $i < (int) $long; $i++) {
            $black[] = [(int) $x + $i - 4, (int) $y - 4];
        }
    }
    $expected = [];
    for ($y = 0; $y < $squares->getWidth(); $y++) {
        for ($x = 0; $x < $squares->getWidth(); $x++) {
            if ($squares->get($x, $y) === 1) {
                $expected[] = [$x, $y];
            }
        }
    }

    expect($drawing->size)->toBe($squares->getWidth() + 8)->and($black)->toBe($expected);
});

it('may stand on a page to print', function (): void {
    $qr = QrDrawing::of('https://dorodi.example/x');
    $page = '<!doctype html><html lang="bn"><head><meta charset="utf-8"><title>A</title></head><body><svg class="qr" viewBox="0 0 '."{$qr->size} {$qr->size}".'"><path d="'.$qr->path.'"/></svg></body></html>';

    expect(new PrintPage($page))->toBeInstanceOf(PrintPage::class);
});

it('takes an address and nothing else', function (string $text): void {
    expect(fn () => QrDrawing::of($text))->toThrow(InvalidArgumentException::class);
})->with(['', 'দরদী', 'two words', "a\n"]);
