<?php

declare(strict_types=1);

use App\Core\Money\Money;
use App\Core\Money\TakaInWords;

/* The total of a paper in words (plan-WP-13 decision 35), counted the way Bangladesh counts: hundred, thousand, lakh, crore. */

it('writes a sum in Bangla and in English', function (int $taka, string $bangla, string $english): void {
    expect(TakaInWords::of(Money::of($taka), 'bn'))->toBe($bangla)->and(TakaInWords::of(Money::of($taka), 'en'))->toBe($english);
})->with([
    [0, 'শূন্য টাকা মাত্র', 'Zero taka only'],
    [1, 'এক টাকা মাত্র', 'One taka only'],
    [19, 'উনিশ টাকা মাত্র', 'Nineteen taka only'],
    [47, 'সাতচল্লিশ টাকা মাত্র', 'Forty-seven taka only'],
    [100, 'একশত টাকা মাত্র', 'One hundred taka only'],
    [500, 'পাঁচশত টাকা মাত্র', 'Five hundred taka only'],
    [999, 'নয়শত নিরানব্বই টাকা মাত্র', 'Nine hundred ninety-nine taka only'],
    [1000, 'এক হাজার টাকা মাত্র', 'One thousand taka only'],
    [1250, 'এক হাজার দুইশত পঞ্চাশ টাকা মাত্র', 'One thousand two hundred fifty taka only'],
    [20060, 'বিশ হাজার ষাট টাকা মাত্র', 'Twenty thousand sixty taka only'],
    [100000, 'এক লাখ টাকা মাত্র', 'One lakh taka only'],
    [1234567, 'বারো লাখ চৌত্রিশ হাজার পাঁচশত সাতষট্টি টাকা মাত্র', 'Twelve lakh thirty-four thousand five hundred sixty-seven taka only'],
    [10000000, 'এক কোটি টাকা মাত্র', 'One crore taka only'],
    [1230000001, 'একশত তেইশ কোটি এক টাকা মাত্র', 'One hundred twenty-three crore one taka only'],
    [100000000000000, 'এক কোটি কোটি টাকা মাত্র', 'One crore crore taka only'],
]);

it('has a word of its own for every number up to 99, in both languages, in the one spelling of Unicode', function (): void {
    foreach (['bn', 'en'] as $locale) {
        $words = array_map(static fn (int $taka): string => TakaInWords::of(Money::of($taka), $locale), range(0, 99));
        expect(array_unique($words))->toHaveCount(100);
        foreach ($words as $word) {
            expect(Normalizer::isNormalized($word, Normalizer::FORM_C))->toBeTrue($word);
        }
    }
});

it('knows two languages', fn () => TakaInWords::of(Money::of(5), 'fr'))->throws(InvalidArgumentException::class);
