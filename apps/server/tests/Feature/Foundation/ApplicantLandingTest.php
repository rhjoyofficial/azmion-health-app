<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\SurfaceLanding;
use App\Core\Crypto\BlindIndex;
use App\Models\User;
use App\Modules\Accounts\Http\Middleware\EnsureConsentCurrent;
use App\Modules\Foundation\Http\Middleware\EnsureDeviceSessionActive;
use App\Modules\Foundation\Http\Middleware\EnsureSurface;
use App\Modules\Foundation\Http\Middleware\IdleTimeout;
use App\Modules\Foundation\Http\Middleware\Landing;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;

/*
 * The first page of a doctor account that holds no role yet (plan-WP-11 decision 4, CR-11-24): the application page,
 * never a 403. The Doctors module registers the real landing later; here a class of the test plays its part, on a page
 * of the test, so what is proved is the Foundation half: who is asked, when, and what happens with the answer.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    Route::middleware(['web', 'auth', 'device-session', 'surface:console', 'idle'])
        ->get('/console/wp11k-application', fn (Request $request): string => 'the application of '.$request->user()?->id.' '.session('wp11k'));
});

/** Registers a landing that answers with $answer(user, surface); returns the calls it got as [user id, surface]. */
function wp11k_landing(Closure $answer, string $name = 'wp11k.landing'): ArrayObject
{
    $calls = new ArrayObject;
    app()->instance($name, new class($answer, $calls) implements SurfaceLanding
    {
        public function __construct(private readonly Closure $answer, private readonly ArrayObject $calls) {}

        public function landingFor(User $user, string $surface): ?string
        {
            $this->calls->append([$user->id, $surface]);

            return ($this->answer)($user, $surface);
        }
    });
    app()->tag([$name], SurfaceLanding::TAG);

    return $calls;
}

/** What the Doctors module will answer: a doctor account with no role goes to its application. */
function wp11k_applicants(): ArrayObject
{
    return wp11k_landing(fn (User $user, string $surface): ?string => $surface === 'console' && $user->account_kind === 'doctor'
        && ! UserRole::query()->where('user_id', $user->id)->exists() ? '/console/wp11k-application' : null);
}

/** A doctor account with a PIN and no role, as a sign-up will leave it. */
function wp11k_applicant(): User
{
    $user = FactorsFixtures::user([], kind: 'doctor');
    $phone = FlowsFixtures::phone();
    $user->forceFill(['phone_enc' => $phone, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $phone)])->save();

    return $user->refresh();
}

it('lands a doctor with no role on the application page after a real sign-in, with 200 and never a 403', function (): void {
    wp11k_applicants();
    $doctor = wp11k_applicant();

    FlowsFixtures::webSignIn($doctor, 'console')->assertRedirect('/console');
    $this->get('/console')->assertRedirect('/console/wp11k-application');
    $this->get('/console/wp11k-application')->assertOk()->assertSee($doctor->id);
});

it('still answers 403 on the home for a doctor with no role when nobody has another page for them', function (): void {
    $doctor = wp11k_applicant();
    $this->actingAs($doctor)->withSession(FlowsFixtures::webSession($doctor, Surface::Console))
        ->get('/console')->assertForbidden();

    wp11k_landing(fn (): ?string => null);
    $this->get('/console')->assertForbidden();
});

it('lands a doctor with a role, a patient and every staff login on the home as before', function (string $role, Surface $surface): void {
    $calls = wp11k_applicants();
    $user = $role === 'PAT' ? FlowsFixtures::patient() : FlowsFixtures::login([$role]);

    $this->actingAs($user)->withSession(FlowsFixtures::webSession($user, $surface))
        ->get('/'.$surface->prefix())->assertOk();

    expect($calls->getArrayCopy())->toBe([[$user->id, $surface->prefix()]]);
})->with([
    'doctor' => ['DOC', Surface::Console],
    'duty doctor' => ['DUT', Surface::Console],
    'patient' => ['PAT', Surface::PatientWeb],
    'operations' => ['OPS', Surface::Admin],
    'medical lead' => ['ML', Surface::Admin],
    'admin' => ['ADM', Surface::Admin],
    'partner' => ['PU', Surface::Admin],
]);

it('asks nobody before the sign-in, the surface and the consent are checked', function (): void {
    $calls = wp11k_landing(fn (User $user, string $surface): string => "/{$surface}/wp11k-elsewhere");

    $this->get('/console')->assertRedirect();
    $patient = FlowsFixtures::patient(consent: false);
    // The gate looks only while the account is marked: a new text was published since the last consent.
    $patient->forceFill(['consent_check_due' => true])->save();
    $this->actingAs($patient)->withSession(FlowsFixtures::webSession($patient, Surface::PatientWeb));
    $this->getJson('/console')->assertForbidden();
    expect($this->get('/app')->headers->get('Location'))->toEndWith('/app/consent/renew')
        ->and($calls->getArrayCopy())->toBe([]);
});

it('stands on the three homes and nowhere else, after the session checks and right before the permission', function (): void {
    $found = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (in_array('landing', $route->gatherMiddleware(), true)) {
            $found[] = $route->getName();
            // The order they really run in, throttling moved forward by Laravel included.
            $run = array_map(fn (mixed $one): string => is_string($one) ? $one : '', app(Router::class)->gatherRouteMiddleware($route));
            $at = fn (string $class): int => (int) array_find_key($run, fn (string $one): bool => str_starts_with($one, $class));
            $before = [EnsureDeviceSessionActive::class, EnsureSurface::class, IdleTimeout::class,
                ...($route->getName() === 'app.home' ? [EnsureConsentCurrent::class] : [])];
            foreach ($before as $class) {
                expect($at($class))->toBeGreaterThan(0)->toBeLessThan($at(Landing::class));
            }
            expect($at('Illuminate\\Auth\\Middleware\\Authorize'))->toBeGreaterThan($at(Landing::class));
        }
    }
    sort($found);

    expect($found)->toBe(['admin.home', 'app.home', 'console.home']);
});

it('takes the first landing that answers and keeps the message of the sign-in for the page the person sees', function (): void {
    wp11k_landing(fn (): ?string => null, 'wp11k.silent');
    wp11k_landing(fn (): string => '/console/wp11k-application', 'wp11k.first');
    $later = wp11k_landing(fn (): string => '/console/wp11k-other', 'wp11k.later');
    $doctor = wp11k_applicant();
    // As the answer of the sign-in left it: flashed there and saved, so it lives for this one request more.
    $this->actingAs($doctor)->withSession(FlowsFixtures::webSession($doctor, Surface::Console) + [
        'wp11k' => 'welcome', '_flash' => ['new' => [], 'old' => ['wp11k']],
    ]);

    $this->get('/console')->assertRedirect('/console/wp11k-application');
    $this->get('/console/wp11k-application')->assertOk()->assertSee('welcome');
    expect($later->getArrayCopy())->toBe([]);
});

it('never sends anybody to another site, another surface or round in a circle', function (string $path): void {
    wp11k_landing(fn (): string => $path);
    $doctor = wp11k_applicant();
    $this->actingAs($doctor)->withSession(FlowsFixtures::webSession($doctor, Surface::Console));

    expect($this->get('/console')->assertStatus(500)->headers->get('Location'))->toBeNull();
})->with([
    'another site' => 'https://evil.example/console/application',
    'another site without a scheme' => '//evil.example/console/x',
    'a backslash' => '/console/\\evil.example',
    'another surface' => '/admin/doctors',
    'a surface that only starts the same' => '/console-x/application',
    'the home itself' => '/console',
    'the home with a slash' => '/console/',
    'a climb' => '/console/../admin',
    'a line break' => "/console/application\n",
    'nothing' => '',
]);
