<?php

declare(strict_types=1);

use App\Core\Ui\BrandTokens;

it('holds the seven design values of Figma page 03 (text = ink/900, owner decision R13)', function (): void {
    expect(BrandTokens::design()->values())->toBe([
        'primary' => '#0E7C74',
        'on_primary' => '#FFFFFF',
        'ai' => '#5B47D6',
        'perk' => '#8A5F00',
        'danger' => '#C62828',
        'surface' => '#FFFFFF',
        'text' => '#0F1B2A',
    ]);
});

it('takes valid admin colours and keeps the design value for every missing token', function (): void {
    $tokens = BrandTokens::fromSetting(['primary' => '#6B3FA0']);

    expect($tokens->values()['primary'])->toBe('#6B3FA0')
        ->and($tokens->values()['danger'])->toBe('#C62828')
        ->and($tokens->problems())->toBe([]);
});

it('drops an invalid value and an unknown token name, naming the problem but never the value', function (): void {
    $tokens = BrandTokens::fromSetting([
        'primary' => '#fff;}</style><script>alert(1)</script>',
        'ai' => 'violet',
        'glow' => '#123456',
        'danger' => '#B00020',
    ]);

    expect($tokens->values()['primary'])->toBe('#0E7C74')
        ->and($tokens->values()['ai'])->toBe('#5B47D6')
        ->and($tokens->values()['danger'])->toBe('#B00020')
        ->and($tokens->values())->not->toHaveKey('glow')
        ->and($tokens->problems())->toHaveCount(3)
        ->and(implode(' ', $tokens->problems()))->not->toContain('alert')
        ->and(implode(' ', $tokens->problems()))->not->toContain('#123456');
});

it('uses the design values when the setting is not an object of tokens', function (mixed $value): void {
    $tokens = BrandTokens::fromSetting($value);

    expect($tokens->values())->toBe(BrandTokens::design()->values())
        ->and($tokens->problems())->not->toBe([]);
})->with([
    'null' => [null],
    'text' => ['#6B3FA0'],
    'list' => [['#6B3FA0']],
    'number' => [42],
]);

it('replaces a failing pair as a whole with the design pair', function (): void {
    // White on a light teal fails 4.5:1: both colours of the pair go back to the design pair.
    $safe = BrandTokens::fromSetting(['primary' => '#7FD0C6', 'on_primary' => '#FFFFFF', 'danger' => '#B00020'])->safe();

    expect($safe->values()['primary'])->toBe('#0E7C74')
        ->and($safe->values()['on_primary'])->toBe('#FFFFFF')
        ->and($safe->values()['danger'])->toBe('#B00020')
        ->and($safe->failingPairs())->toBe([])
        ->and($safe->problems())->toContain('pair on_primary on primary fails 4.5:1');
});

it('always ends with every pair passing, for hostile token sets', function (array $hostile): void {
    $safe = BrandTokens::fromSetting($hostile)->safe();

    expect($safe->failingPairs())->toBe([]);
})->with([
    'light primary' => [['primary' => '#E0F7F4']],
    'dark surface' => [['surface' => '#111111']],
    'text equals surface' => [['text' => '#FFFFFF', 'surface' => '#FFFFFF']],
    'everything grey' => [['primary' => '#888888', 'on_primary' => '#999999', 'ai' => '#AAAAAA', 'perk' => '#BBBBBB',
        'danger' => '#CCCCCC', 'surface' => '#777777', 'text' => '#808080']],
    'black on black' => [['text' => '#000000', 'surface' => '#000000', 'primary' => '#000000', 'on_primary' => '#000000']],
]);

it('gives CSS variables only from fixed names and checked hex values', function (): void {
    $vars = BrandTokens::fromSetting(['primary' => '#6B3FA0'])->safe()->cssVariables();

    expect($vars['--dorodi-primary-600'])->toBe('#6B3FA0')
        ->and($vars['--text-primary'])->toBe('#0F1B2A')
        ->and($vars['--text-on-primary'])->toBe('#FFFFFF')
        ->and($vars['--surface-card'])->toBe('#FFFFFF')
        ->and($vars['--dorodi-danger-600'])->toBe('#C62828');

    foreach ($vars as $name => $value) {
        expect($name)->toMatch('/\A--[a-z0-9-]+\z/')
            ->and($value)->toMatch('/\A#[0-9A-F]{6}\z/');
    }
});

it('gives the exact Figma values as CSS variables for the design set', function (): void {
    $vars = BrandTokens::design()->safe()->cssVariables();

    expect($vars['--dorodi-primary-50'])->toBe('#E7F5F3')
        ->and($vars['--dorodi-primary-700'])->toBe('#0A5F59')
        ->and($vars['--dorodi-ai-600'])->toBe('#5B47D6')
        ->and($vars['--dorodi-perk-700'])->toBe('#8A5F00');
});
