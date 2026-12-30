<?php

declare(strict_types=1);

use App\Modules\Support\Support\OurLinks;
use App\Modules\Support\Support\SupportProblem;
use App\Modules\Support\Support\WebAddresses;

/*
 * One place knows what an address in a text is (plan-WP-15 decisions 5 and 21): the editor of the messages lets none stand, and our
 * people send only addresses of our own pages. What the eye or a phone reads as a link counts, however it is written.
 */

beforeEach(fn () => config(['app.url' => 'https://app.dorodi.example']));

it('lets only addresses of our own pages through', function (string $words): void {
    expect(WebAddresses::any($words))->toBeTrue()->and(WebAddresses::foreign($words))->toBeTrue()
        ->and(fn () => OurLinks::check($words))->toThrow(SupportProblem::class, 'foreign_link');
})->with([
    'another site' => ['Look at https://evil.example/x'],
    'without http' => ['Go to evil.example now'],
    'www' => ['www.evil'],
    'ours as a beginning' => ['https://app.dorodi.example.evil.example/pay'],
    'ours as a login' => ['https://app.dorodi.example@evil.example/pay'],
    'ours as a login, hidden by a slash' => ['https://app.dorodi.example\\@evil.example'],
    'another one behind ours, after a comma' => ['https://app.dorodi.example/x,https://evil.example'],
    'another one behind ours, without http' => ['https://app.dorodi.example/x,evil.example'],
    'another one behind ours, glued' => ['https://app.dorodi.example/xhttps://evil.example'],
    'another one in the question of ours' => ['https://app.dorodi.example/go?to=https://evil.example'],
    'the same, written with percent signs' => ['https://app.dorodi.example/go?to=https%3A%2F%2Fevil.example'],
    'before ours' => ['evil.example/https://app.dorodi.example/x'],
    'Chinese dot' => ["evil\u{3002}example"],
    'half dot' => ["evil\u{FF61}example"],
    'wide dot' => ["evil\u{FF0E}example"],
    'one-dot leader' => ["evil\u{2024}example"],
    'wide letters' => ["\u{FF45}\u{FF56}\u{FF49}\u{FF4C}.example"],
    'a sign of no width in it' => ["evil\u{200B}.ex\u{200D}ample"],
    'soft hyphen in it' => ["evil.\u{00AD}example"],
    'a sign that turns the line' => ["evil\u{202E}.example"],
    'a joiner of letters' => ["evil\u{034F}.\u{034F}example"],
    'our name with a hidden end' => ["https://app.dorodi.example\u{200B}.evil.example/x"],
    'a number for a name' => ['Open 203.0.113.7/pay'],
    'a number with a port' => ['203.0.113.7:8080'],
    'a number with http' => ['http://203.0.113.7'],
    'http instead of https' => ['http://app.dorodi.example/x'],
    'another port' => ['https://app.dorodi.example:8443/x'],
    'another kind of address' => ['ftp://app.dorodi.example/x'],
    'a mail address' => ['write to help@evil.example'],
    'our name without https' => ['app.dorodi.example/x'],
    'Bangla letters' => ['দেখুন খারাপ.বাংলা এখন'],
    'letters that are broken' => ["https://evil.example \xFF"],
]);

it('takes addresses of ours, wherever they stand in a sentence', function (string $words): void {
    expect(WebAddresses::any($words))->toBeTrue()->and(WebAddresses::foreign($words))->toBeFalse();
    OurLinks::check($words);
})->with([
    'the first page' => ['https://app.dorodi.example'],
    'with a full stop' => ['Look at https://app.dorodi.example/bn/faq.'],
    'with the Bangla full stop' => ['দেখুন https://app.dorodi.example/bn/faq।'],
    'in brackets' => ['Our page (https://app.dorodi.example/bn/faq) says it'],
    'after a colon' => ['Here:https://app.dorodi.example/bn/faq'],
    'large letters' => ['HTTPS://App.Dorodi.Example/bn/faq'],
    'the usual port' => ['https://app.dorodi.example:443/bn/faq'],
    'two of ours' => ['https://app.dorodi.example/a,https://app.dorodi.example/b'],
    'with a question' => ['https://app.dorodi.example/bookings?page=2#top'],
]);

it('takes a text without an address', function (string $words): void {
    expect(WebAddresses::any($words))->toBeFalse()->and(WebAddresses::foreign($words))->toBeFalse();
})->with([
    'a time' => ['Take it at 9.30, then call us.'],
    'sums' => ['500.50 taka, 1.234.567 in all'],
    'a date' => ['on 17.01.2027'],
    'a short word' => ['at 5 p.m. today'],
    'Bangla with its joiners' => ["র\u{200D}্যাব আর ক্\u{200C}ষ। আসুন।"],
    'nothing' => [''],
]);

it('never changes the text it looks at', function (): void {
    $words = "র\u{200D}্যাব";
    OurLinks::check($words);
    expect($words)->toBe("র\u{200D}্যাব");
});
