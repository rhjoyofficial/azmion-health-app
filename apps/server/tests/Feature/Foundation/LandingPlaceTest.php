<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\SurfaceLanding;
use App\Models\User;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Facades\Route;
use Tests\Support\FlowsFixtures;

/*
 * The middleware `landing` (plan-WP-11 decision 4) belongs on the home of a web surface, after the sign-in check. Put
 * anywhere else it stops with an error a developer sees at once, instead of asking the modules about a surface that does
 * not exist or about nobody.
 */

beforeEach(function (): void {
    FlowsFixtures::boot();
    $this->asked = new ArrayObject;
    app()->instance('wp11kf.landing', new class($this->asked) implements SurfaceLanding
    {
        public function __construct(private readonly ArrayObject $asked) {}

        public function landingFor(User $user, string $surface): ?string
        {
            $this->asked->append($surface);

            return null;
        }
    });
    app()->tag(['wp11kf.landing'], SurfaceLanding::TAG);
});

it('refuses to run on a route outside the three surfaces, and asks no module', function (): void {
    Route::middleware(['web', 'auth', 'landing'])->get('/wp11kf-elsewhere/home', fn (): string => 'home');
    $user = FlowsFixtures::login(['OPS']);
    $this->withoutExceptionHandling()->actingAs($user)->withSession(FlowsFixtures::webSession($user, Surface::Admin));

    expect(fn () => $this->get('/wp11kf-elsewhere/home'))->toThrow(LogicException::class, 'landing belongs on the home of a web surface')
        ->and($this->asked->getArrayCopy())->toBe([]);
});

it('refuses to run for nobody: on a route without the sign-in check', function (): void {
    Route::middleware(['web', 'landing'])->get('/console/wp11kf-open', fn (): string => 'open');
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/console/wp11kf-open'))->toThrow(LogicException::class, 'landing belongs on the home of a web surface')
        ->and($this->asked->getArrayCopy())->toBe([]);
});
