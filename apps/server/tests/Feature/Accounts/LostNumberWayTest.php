<?php

declare(strict_types=1);

use Tests\Support\AccessFixtures;
use Tests\Support\AuthPagesContract;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * Finding 61 of the walk of WP-26: the page for somebody who lost the old number worked and nothing led there. The sign-in and "Forgot PIN"
 * name it, also while they wait for a code that goes to a dead SIM.
 */

beforeEach(function (): void {
    $this->withoutVite();
    AccessFixtures::boot();
});

it('names the way on the sign-in and on Forgot PIN, before and after the code was sent, and it opens', function (string $page, string $component, string $props): void {
    foreach (['phone', 'code'] as $step) {
        if ($step === 'code') {
            PeopleFixtures::form('post', "{$page}/code", ['phone' => FlowsFixtures::phone()], $page)->assertRedirect();
        }
        // The helper takes `problem` off every page as a shared prop.
        [$shown, $sent] = PeopleFixtures::page($page);
        expect($shown)->toBe($component)->and($sent['step'])->toBe($step)->and(AuthPagesContract::mismatches($props, $sent + ['problem' => null]))->toBe([])
            ->and($sent['actions']['lostNumber'] ?? null)->toBe('/app/lost-number');
    }

    expect(PeopleFixtures::page('/app/lost-number')[0])->toBe('patient/auth/lost-number');
})->with([
    ['/app/sign-in', 'patient/auth/sign-in', 'SignInPageProps'],
    ['/app/pin/forgot', 'patient/auth/forgot-pin', 'ForgotPinPageProps'],
]);

it('names no such way to staff and doctors, whose number support does not move', function (string $surface): void {
    [, $props] = PeopleFixtures::page("/{$surface}/sign-in");

    expect($props['actions'])->toHaveKey('lostNumber', null);
})->with(['console', 'admin']);
