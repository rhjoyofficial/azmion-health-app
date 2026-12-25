<?php

declare(strict_types=1);

use App\Core\Settings\SettingsService;
use App\Modules\Foundation\Models\DeviceSession;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FlowsFixtures;
use Tests\Support\SettingsFixtures;

/*
 * A write that came after the session had ended was not done, and the sign-in page says so (review of wp/18a-failed, M1).
 * Without it the person reads "signed out" at most, and believes that the last step is saved.
 */

beforeEach(function (): void {
    $this->withoutVite();
    $this->clock = FlowsFixtures::boot();
    Route::middleware('web')->post('/_lost/expired', fn () => throw new TokenMismatchException);
    Route::middleware('web')->get('/_lost/open', fn () => Inertia\Inertia::render('error', ['status' => 404]));
    Route::getRoutes()->refreshNameLookups();
});

/**
 * Follows the answer as the browser does, until a page comes.
 *
 * @param  TestResponse<Response>  $response
 * @return TestResponse<Response>
 */
function lostStepFollow(TestResponse $response): TestResponse
{
    for ($i = 0; $i < 4 && $response->isRedirect(); $i++) {
        $response = test()->withHeaders(SettingsFixtures::inertia())->get((string) $response->headers->get('Location'));
    }

    return $response->assertOk();
}

/** @return TestResponse<Response> */
function lostStepSend(string $from, string $url): TestResponse
{
    return test()->withHeaders([...SettingsFixtures::inertia(), 'Referer' => url($from)])->post($url);
}

it('says it when the token was too old and the session is over', function (string $page, string $component): void {
    lostStepFollow(lostStepSend($page, '/_lost/expired'))
        ->assertJsonPath('component', $component)
        ->assertJsonPath('props.notice', 'signed_out_unsaved');

    // Once: the next look at the page is a plain one.
    lostStepFollow($this->withHeaders(SettingsFixtures::inertia())->get("{$page}/sign-in"))->assertJsonPath('props.notice', null);
})->with([
    'patient' => ['/app', 'patient/auth/sign-in'],
    'console' => ['/console', 'console/auth/sign-in'],
    'admin' => ['/admin', 'admin/auth/sign-in'],
]);

it('says it when a write reaches a route that asks for a sign-in', function (): void {
    lostStepFollow($this->withHeaders([...SettingsFixtures::inertia(), 'Referer' => url('/app')])->put('/app/account/preferences', []))
        ->assertJsonPath('props.notice', 'signed_out_unsaved');
});

it('says it when the write itself ran into the idle end', function (): void {
    FlowsFixtures::webSignIn(FlowsFixtures::patient(), 'app')->assertRedirect('/app');
    $this->clock->advance('PT'.app(SettingsService::class)->int('sessions.patient_web_idle_minutes').'M');

    lostStepFollow($this->withHeaders([...SettingsFixtures::inertia(), 'Referer' => url('/app')])->put('/app/account/preferences', []))
        ->assertJsonPath('props.notice', 'signed_out_unsaved');
});

it('says it when the device was signed out elsewhere', function (): void {
    $user = FlowsFixtures::patient();
    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app');
    DeviceSession::query()->where('user_id', $user->id)->update(['revoked_at' => $this->clock->now()]);

    lostStepFollow($this->withHeaders([...SettingsFixtures::inertia(), 'Referer' => url('/app')])->put('/app/account/preferences', []))
        ->assertJsonPath('props.notice', 'signed_out_unsaved');
});

it('does not say it when nothing was lost', function (Closure $end, ?string $notice): void {
    FlowsFixtures::webSignIn(FlowsFixtures::patient(), 'app')->assertRedirect('/app');

    lostStepFollow($end())->assertJsonPath('props.notice', $notice);
})->with([
    'only looked at a page' => [function () {
        test()->clock->advance('PT'.app(SettingsService::class)->int('sessions.patient_web_idle_minutes').'M');

        return test()->withHeaders(SettingsFixtures::inertia())->get('/app');
    }, 'signed_out_idle'],
    'pressed "Stay signed in" too late' => [function () {
        test()->clock->advance('PT'.app(SettingsService::class)->int('sessions.patient_web_idle_minutes').'M');

        return lostStepSend('/app', '/session/keepalive');
    }, 'signed_out_idle'],
    'signed out' => [fn () => lostStepSend('/app', '/sign-out'), 'signed_out'],
]);

it('says nothing of a lost step to a guest who wanted to sign out', function (): void {
    lostStepFollow(lostStepSend('/app', '/sign-out'))->assertJsonPath('props.notice', null);
});

it('says nothing of a lost step to a guest who signs out on a page that was open too long', function (): void {
    // Laravel does not ask for the token in tests, so this one asks, as it does for a browser.
    app()->instance(PreventRequestForgery::class, new class(app(), app(Encrypter::class)) extends PreventRequestForgery
    {
        protected function runningUnitTests(): bool
        {
            return false;
        }
    });

    lostStepFollow(lostStepSend('/app', '/sign-out')->assertStatus(303)->assertRedirect('/app')->assertSessionMissing('errors'))
        ->assertJsonPath('component', 'patient/auth/sign-in')
        ->assertJsonPath('props.notice', null);
});

it('leaves the notice on a page that needs no sign-in to the toast', function (): void {
    lostStepFollow(lostStepSend('/_lost/open', '/_lost/expired'))->assertJsonPath('component', 'error')->assertJsonPath('props.errors', ['expired' => '']);
    lostStepFollow($this->withHeaders(SettingsFixtures::inertia())->get('/app/sign-in'))->assertJsonPath('props.notice', null);
});
