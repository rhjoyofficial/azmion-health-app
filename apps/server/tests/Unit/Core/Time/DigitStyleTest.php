<?php

declare(strict_types=1);

use App\Core\Time\DigitStyle;

it('reads the lang.digits setting values', function (): void {
    expect(DigitStyle::from('latin'))->toBe(DigitStyle::Latin)
        ->and(DigitStyle::from('bangla'))->toBe(DigitStyle::Bangla)
        ->and(DigitStyle::tryFrom('arabic'))->toBeNull();
});

it('turns every Latin digit into a Bangla digit', function (): void {
    expect(DigitStyle::Bangla->apply('0123456789'))->toBe('০১২৩৪৫৬৭৮৯');
});

it('turns every Bangla digit into a Latin digit, for typed input', function (): void {
    expect(DigitStyle::Latin->apply('০১২৩৪৫৬৭৮৯'))->toBe('0123456789');
});

it('leaves everything that is not a digit alone', function (): void {
    expect(DigitStyle::Bangla->apply('Room 12, ঢাকা 1207 at 8:05 pm'))->toBe('Room ১২, ঢাকা ১২০৭ at ৮:০৫ pm')
        ->and(DigitStyle::Latin->apply('no digits here'))->toBe('no digits here')
        ->and(DigitStyle::Bangla->apply(''))->toBe('');
});

it('is a no-op on text already in its own style, and round-trips', function (): void {
    $text = 'Visit 15/01/2027, fee 1,250৳';

    expect(DigitStyle::Latin->apply($text))->toBe($text)
        ->and(DigitStyle::Latin->apply(DigitStyle::Bangla->apply($text)))->toBe($text);
});

it('fixes mixed text into one style', function (): void {
    expect(DigitStyle::Latin->apply('১2৩4'))->toBe('1234')
        ->and(DigitStyle::Bangla->apply('১2৩4'))->toBe('১২৩৪');
});
