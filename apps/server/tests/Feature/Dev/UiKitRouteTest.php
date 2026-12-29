<?php

declare(strict_types=1);

use App\Http\Dev\DevRoutes;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

// Three locks (plan-WP-06 decision 29, R10): APP_ENV local AND APP_DEBUG AND DEV_UI_KIT. Off by default.

it('has no dev route in testing, as the app booted', function (): void {
    expect(Route::has('dev.ui-kit'))->toBeFalse();

    $this->get('/dev/ui-kit')->assertNotFound();
    $this->get('/dev/ui-kit/layouts/admin')->assertNotFound();
});

it('registers nothing unless all three locks are open', function (string $environment, bool $debug, bool $flag): void {
    uiKitEnvironment($environment, $debug, $flag);
    uiKitRegister();

    expect(DevRoutes::enabled())->toBeFalse()
        ->and(Route::has('dev.ui-kit'))->toBeFalse();

    $this->get('/dev/ui-kit')->assertNotFound();
})->with([
    'production, debug, flag' => ['production', true, true],
    'testing, debug, flag' => ['testing', true, true],
    'local, no debug, flag' => ['local', false, true],
    'local, debug, no flag' => ['local', true, false],
]);

it('serves the gallery and the five layout pages on a developer PC', function (): void {
    uiKitEnvironment('local', true, true);
    uiKitRegister();
    $this->withoutVite();

    expect(Route::has('dev.ui-kit'))->toBeTrue();

    $this->get('/dev/ui-kit')->assertOk()->assertInertia(fn (Assert $page) => $page->component('dev/ui-kit'));

    foreach (['website', 'patient', 'console', 'admin', 'lite'] as $layout) {
        $this->get("/dev/ui-kit/layouts/{$layout}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component("dev/ui-kit/layouts/{$layout}")->where('state', 'filled'));
    }

    $this->get('/dev/ui-kit/layouts/settings')->assertNotFound();
});

it('answers 404 from the controller too when the environment is no longer local (second lock)', function (): void {
    uiKitEnvironment('local', true, true);
    uiKitRegister();
    $this->withoutVite();

    app()->detectEnvironment(fn (): string => 'production');

    $this->get('/dev/ui-kit')->assertNotFound();
    $this->get('/dev/ui-kit/layouts/admin')->assertNotFound();
});

it('lets the gallery switches reach the shared props and the brand style (R9)', function (): void {
    uiKitEnvironment('local', true, true);
    uiKitRegister();
    $this->withoutVite();

    $response = $this->get('/dev/ui-kit?brand=alt&lang=bn&digits=bangla&theme=night&large=1&low=1')->assertOk();
    $props = $response->viewData('page')['props'];

    expect($props['brand']['css_vars']['--dorodi-primary-600'])->toBe('#6B3FA0')
        ->and($props['brand']['name'])->toBe('দরদী')
        ->and($props['prefs'])->toMatchArray(['locale' => 'bn', 'digits' => 'bangla', 'theme' => 'dark', 'large_text' => true, 'low_data' => true])
        ->and($response->getContent())->toContain('--dorodi-primary-600: #6B3FA0;')
        ->and($response->getContent())->toContain('<html lang="bn" class="dark large-text" data-low-data>');

    $plain = $this->get('/dev/ui-kit?lang=xx&digits=roman&theme=sepia')->viewData('page')['props'];

    expect($plain['prefs'])->toMatchArray(['locale' => 'en', 'digits' => 'latin', 'theme' => 'light'])
        ->and($plain['brand']['css_vars']['--dorodi-primary-600'])->toBe('#0E7C74');
});

it('lets the theme switch pick the device setting (round 1 bug 2)', function (): void {
    uiKitEnvironment('local', true, true);
    uiKitRegister();
    $this->withoutVite();

    $props = $this->get('/dev/ui-kit?theme=device')->viewData('page')['props'];

    expect($props['prefs']['theme'])->toBe('system')
        ->and($props['switches']['theme'])->toBe('device');
});

it('passes the layout state switch through, allow-listed', function (): void {
    uiKitEnvironment('local', true, true);
    uiKitRegister();
    $this->withoutVite();

    foreach (['empty', 'loading', 'error', 'partial', 'offline'] as $state) {
        $this->get("/dev/ui-kit/layouts/console?state={$state}")
            ->assertInertia(fn (Assert $page) => $page->where('state', $state));
    }

    $this->get('/dev/ui-kit/layouts/console?state=<b>')->assertInertia(fn (Assert $page) => $page->where('state', 'filled'));
});
