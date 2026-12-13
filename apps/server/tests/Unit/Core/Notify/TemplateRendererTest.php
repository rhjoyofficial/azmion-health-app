<?php

declare(strict_types=1);

use App\Core\Notify\InvalidPlaceholderValue;
use App\Core\Notify\MissingPlaceholder;
use App\Core\Notify\TemplateRenderer;
use App\Core\Time\DigitStyle;

beforeEach(function (): void {
    $this->renderer = new TemplateRenderer;
});

it('fills every placeholder, with or without spaces inside the braces, and repeats', function (): void {
    $text = 'Hello {{name}}, your consult with {{ doctor_name }} starts {{starts}}. Bye {{name}}.';

    expect($this->renderer->render($text, ['name' => 'Karim', 'doctor_name' => 'Dr. Rahman', 'starts' => '15/01/2027 12:00']))
        ->toBe('Hello Karim, your consult with Dr. Rahman starts 15/01/2027 12:00. Bye Karim.');
});

it('refuses a template whose placeholder has no value, naming every missing one', function (): void {
    expect(fn () => $this->renderer->render('{{doctor_name}} at {{starts}} serial {{serial}}', ['starts' => 'now']))
        ->toThrow(MissingPlaceholder::class, 'missing value for placeholder: doctor_name, serial');
});

it('ignores values the template does not use, because one value set feeds every channel', function (): void {
    expect($this->renderer->render('Booking for {{starts}}', ['starts' => '12:00', 'doctor_name' => 'Dr. Rahman']))
        ->toBe('Booking for 12:00');
});

it('writes whole numbers in the digit style and leaves text, including its digits, as given', function (): void {
    $text = 'Serial {{serial}}, code {{code}}';
    $values = ['serial' => 1250, 'code' => 'BMDC-A123'];

    expect($this->renderer->render($text, $values, DigitStyle::Latin))->toBe('Serial 1250, code BMDC-A123')
        ->and($this->renderer->render($text, $values, DigitStyle::Bangla))->toBe('Serial ১২৫০, code BMDC-A123');
});

it('refuses values that are not text or whole numbers', function (mixed $value): void {
    expect(fn () => $this->renderer->render('{{x}}', ['x' => $value]))->toThrow(InvalidPlaceholderValue::class, 'placeholder x');
})->with([
    'float' => [12.5],
    'null' => [null],
    'array' => [['a']],
    'bool' => [true],
]);

it('fills in one pass: a value holding {{...}} is never filled again', function (): void {
    expect($this->renderer->render('Hi {{name}}', ['name' => '{{secret}}', 'secret' => 'leak']))->toBe('Hi {{secret}}');
});

it('leaves text that only looks like a placeholder alone', function (): void {
    expect($this->renderer->render('{{ }} {{Name}} {{1x}} {single}', []))->toBe('{{ }} {{Name}} {{1x}} {single}');
});

it('keeps a title on one line', function (): void {
    expect($this->renderer->renderTitle("Booking\n confirmed  for {{name}}", ['name' => "Karim\nAli"]))
        ->toBe('Booking confirmed for Karim Ali');
});

it('lists the placeholders once each, in order of first use', function (): void {
    expect($this->renderer->placeholders('{{b}} {{a}} {{ b }}'))->toBe(['b', 'a']);
});
