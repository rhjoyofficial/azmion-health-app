<?php

declare(strict_types=1);

use App\Core\Phone\BdPhone;
use App\Core\Phone\InvalidPhone;

// plan-WP-07 decision 4: a Bangladesh mobile number in, E.164 out; anything else is refused (422 phone_invalid).

it('turns every accepted way of typing a number into E.164', function (string $typed, string $e164): void {
    expect(BdPhone::parse($typed))->toBe($e164)
        ->and(BdPhone::tryParse($typed))->toBe($e164);
})->with([
    'local 01' => ['01712345678', '+8801712345678'],
    'plus 880' => ['+8801712345678', '+8801712345678'],
    '880 without plus' => ['8801712345678', '+8801712345678'],
    'dashes' => ['017-1234-5678', '+8801712345678'],
    'spaces' => ['01712 345 678', '+8801712345678'],
    'spaces and dashes with +880' => ['+880 1712-345678', '+8801712345678'],
    'leading and trailing spaces' => ['  01812345678 ', '+8801812345678'],
    'Bangla digits' => ['০১৭১২৩৪৫৬৭৮', '+8801712345678'],
    'Bangla digits with +৮৮০' => ['+৮৮০১৯১২৩৪৫৬৭৮', '+8801912345678'],
    'operator 013' => ['01312345678', '+8801312345678'],
    'operator 014' => ['01412345678', '+8801412345678'],
    'operator 015' => ['01512345678', '+8801512345678'],
    'operator 016' => ['01612345678', '+8801612345678'],
    'operator 019' => ['01912345678', '+8801912345678'],
    'the sample block' => ['01300000042', '+8801300000042'],
]);

it('refuses anything that is not a Bangladesh mobile number', function (string $typed): void {
    expect(BdPhone::tryParse($typed))->toBeNull()
        ->and(fn () => BdPhone::parse($typed))->toThrow(InvalidPhone::class);
})->with([
    'empty' => [''],
    'letters' => ['abcdefghijk'],
    'operator 012' => ['01212345678'],
    'operator 011' => ['01112345678'],
    'operator 010' => ['01012345678'],
    'ten digits' => ['0171234567'],
    'twelve digits' => ['017123456789'],
    'no prefix' => ['1712345678'],
    '00880 prefix' => ['008801712345678'],
    '+880 with a 0 kept' => ['+88001712345678'],
    'another country' => ['+919876543210'],
    'trailing letter' => ['+8801712345678x'],
    'underscore' => ['01712_345678'],
    'dot' => ['01712.345678'],
    'landline' => ['029876543'],
]);

it('shows only the last 3 digits (spec/03 8.6)', function (): void {
    expect(BdPhone::mask('+8801712345678'))->toBe('*******678')
        ->and(BdPhone::mask(BdPhone::parse('01300000042')))->toBe('*******042');
});

it('never puts the typed number into the refusal', function (): void {
    try {
        BdPhone::parse('01212345678');
        $this->fail('expected InvalidPhone');
    } catch (InvalidPhone $refusal) {
        expect($refusal->getMessage())->not->toContain('1212345678')
            ->and($refusal->problemCode)->toBe('phone_invalid');
    }
});
