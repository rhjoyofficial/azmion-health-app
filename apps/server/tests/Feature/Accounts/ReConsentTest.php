<?php

declare(strict_types=1);

use App\Modules\Accounts\Actions\ConsentStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\FlowsFixtures;

// plan-WP-07 decision 23 (consent gate), R14: a new version of a required sign-up text is agreed before going on.

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

it('a new required version opens the consent gate after the PIN, on the app and the web (decision 23)', function (): void {
    $user = FlowsFixtures::patient();
    AccountsFlowsFixtures::publishNewVersion();

    FlowsFixtures::apiSignIn($user)->assertJsonPath('next_step', 'gate')->assertJsonPath('gate', 'consent')->assertJsonMissingPath('token');
    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app/sign-in/gates/consent');
    $this->assertGuest();
});

it('agreeing at the app gate records the new version and finishes the sign-in', function (): void {
    $user = FlowsFixtures::patient();
    AccountsFlowsFixtures::publishNewVersion();
    $ticket = (string) FlowsFixtures::apiSignIn($user)->json('ticket');

    $this->postJson('/api/v1/auth/gates/consent', [
        'ticket' => $ticket, 'ticks' => ['signup_required' => true, 'signup_optional' => false], 'versions' => AccountsFlowsFixtures::versions(), 'shownLocale' => 'bn',
    ])->assertOk()->assertJsonPath('next_step', 'signed_in');

    expect(app(ConsentStatus::class)->isCurrent($user->refresh()))->toBeTrue();
});

it('declining the required text at the gate signs nobody in (consent_required)', function (): void {
    $user = FlowsFixtures::patient();
    AccountsFlowsFixtures::publishNewVersion();
    $ticket = (string) FlowsFixtures::apiSignIn($user)->json('ticket');

    $this->postJson('/api/v1/auth/gates/consent', [
        'ticket' => $ticket, 'ticks' => ['signup_required' => false], 'versions' => AccountsFlowsFixtures::versions(), 'shownLocale' => 'bn',
    ])->assertStatus(422)->assertJsonPath('code', 'consent_required')->assertJsonMissingPath('token');

    expect(app(ConsentStatus::class)->isCurrent($user->refresh()))->toBeFalse()
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count())->toBe(0);
});

it('the web gate shows the new text, and agreeing goes home', function (): void {
    $user = FlowsFixtures::patient();
    $version = AccountsFlowsFixtures::publishNewVersion();
    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app/sign-in/gates/consent');

    $this->get('/app/sign-in/gates/consent')->assertOk()
        ->assertInertia(fn ($page) => $page->component('patient/auth/renew-consent')->has('documents'));
    $this->post('/app/sign-in/gates/consent', ['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => $version], 'shownLocale' => 'bn'])
        ->assertRedirect('/app');

    $this->assertAuthenticatedAs($user);
});

it('a signed-in patient flagged consent_check_due meets the renew page on the web, and agreeing clears the flag', function (): void {
    $user = FlowsFixtures::patient();
    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app');
    $version = AccountsFlowsFixtures::publishNewVersion();
    $user->forceFill(['consent_check_due' => true])->save();

    app('auth')->forgetGuards(); // the next request reads the account afresh, as a real one does
    $this->get('/app')->assertRedirect('/app/consent/renew');

    $this->post('/app/consent/renew', ['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => $version], 'shownLocale' => 'bn'])->assertRedirect();

    expect($user->refresh()->consent_check_due)->toBeFalse();
    $this->get('/app')->assertOk();
});

it('declining at the renew page signs the patient out (R14)', function (): void {
    $user = FlowsFixtures::patient();
    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app');
    $version = AccountsFlowsFixtures::publishNewVersion();
    $user->forceFill(['consent_check_due' => true])->save();

    $this->post('/app/consent/renew', ['ticks' => ['signup_required' => false], 'versions' => ['signup_required' => $version], 'shownLocale' => 'bn'])
        ->assertRedirect('/app/sign-in');

    $this->assertGuest();
});

it('an app token of a patient flagged consent_check_due meets 403 consent_required on a route that needs consent', function (): void {
    $user = FlowsFixtures::patient();
    [$token] = FlowsFixtures::appToken($user);
    AccountsFlowsFixtures::publishNewVersion();
    $user->forceFill(['consent_check_due' => true])->save();
    // No WP-07 API route needs current consent yet (patient feature routes come later): a probe route carries the alias.
    Route::middleware(['api', 'auth:sanctum', 'token-fresh', 'consent-current'])->get('/api/v1/consent-probe', fn () => 'ok');

    $this->getJson('/api/v1/consent-probe', ['Authorization' => "Bearer {$token}"])->assertForbidden()->assertJsonPath('code', 'consent_required');
});
