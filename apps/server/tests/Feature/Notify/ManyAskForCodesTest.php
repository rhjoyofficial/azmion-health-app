<?php

declare(strict_types=1);

use App\Core\Http\RateLimits;
use App\Core\Notify\Pot;
use App\Core\Notify\Pots;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;

/*
 * From 80 % of the pots of the patient codes on, every code page says the same sentence to every number (plan-WP-15 decision 6):
 * said only to some, it would show whose number has a login.
 */

beforeEach(function (): void {
    MessageFixtures::boot();
    RateLimits::register();
    MessageFixtures::parts(['code_known' => 10, 'code_new' => 10]);
});

function manyFill(Pot $pot, int $parts): void
{
    app(Pots::class)->take($pot, $parts);
}

function manySend(string $url, string $phone): TestResponse
{
    $answer = test()->withHeaders(['X-Inertia' => 'true'])->post($url, ['phone' => $phone]);
    test()->flushHeaders();

    return $answer;
}

it('says it from 80 % on, for a number with a login and for one without', function (Pot $pot, string $url, string $page): void {
    User::factory()->withPhone('+8801811000001')->create();
    foreach (['+8801811000001', '+8801911000001'] as $phone) {
        manySend($url, $phone);
        [, $props] = PeopleFixtures::page($page);
        $before[] = $props['manyAskForCodes'];
    }
    manyFill($pot, 8);
    foreach (['+8801811000001', '+8801911000001'] as $phone) {
        manySend($url, $phone);
        [, $props] = PeopleFixtures::page($page);
        $after[] = $props['manyAskForCodes'];
    }

    expect($before)->toBe([false, false])->and($after)->toBe([true, true]);
})->with([Pot::CodeKnown, Pot::CodeNew])->with([
    'sign in' => ['/app/sign-in/code', '/app/sign-in'],
    'forgot PIN' => ['/app/pin/forgot/code', '/app/pin/forgot'],
]);

it('says it on the other pages with a code as well', function (string $page): void {
    manyFill(Pot::CodeNew, 9);
    [, $props] = PeopleFixtures::page($page);

    expect($props['manyAskForCodes'])->toBeTrue();
})->with(['/app/lost-number', '/console/sign-up', '/console/sign-in', '/admin/sign-in']);

it('does not say it because of the messages or the codes of the staff', function (): void {
    foreach ([Pot::CodeStaff, Pot::Normal, Pot::Urgent] as $pot) {
        manyFill($pot, 90);
    }
    [, $props] = PeopleFixtures::page('/app/sign-in');

    expect($props['manyAskForCodes'])->toBeFalse();
});

it('says it in the app as well', function (): void {
    $ask = fn (): mixed => $this->postJson('/api/v1/auth/otp/request', ['phone' => '+8801911000001', 'purpose' => 'sign_in'])->assertStatus(202)->json('many_ask');
    expect($ask())->toBeFalse();
    manyFill(Pot::CodeKnown, 9);
    expect($ask())->toBeTrue();
});
