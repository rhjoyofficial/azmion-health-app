<?php

declare(strict_types=1);

use App\Core\Http\Middleware\CanAny;
use App\Models\User;
use App\Modules\Foundation\Models\UserRole;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/*
 * The route middleware `can_any` (plan-WP-09 decision 46): a page that opens for any ONE of several permission keys
 * (AD-32, the settings list, opens for six). 403 unless the signed-in user holds at least one of the keys; a guest,
 * a list with no key and a key nobody holds are all refused. It only opens the door: what the page then shows is the
 * Policy's (SettingDefinitionPolicy decides per definition).
 */

beforeEach(function (): void {
    $this->seed(PermissionCatalogueSeeder::class);

    // CE holds settings.edit_content, ML holds settings.edit_clinical, ADM holds both, OPS neither (permission-matrix.php).
    Route::get('/_test/can-any', fn (): string => 'opened')->middleware('can_any:settings.edit_content,settings.edit_clinical');
    Route::get('/_test/can-any-empty', fn (): string => 'opened')->middleware('can_any:');
    Route::get('/_test/can-any-unknown', fn (): string => 'opened')->middleware('can_any:no.such.key,another.missing_key');
});

function canAnyUser(string $code): User
{
    $user = User::factory()->kind('staff')->create();
    UserRole::factory()->code($code)->create(['user_id' => $user->id]);

    return $user;
}

it('is the route middleware alias can_any', function (): void {
    expect(app(Router::class)->getMiddleware()['can_any'] ?? null)->toBe(CanAny::class);
});

it('opens for a user who holds any one of the keys', function (string $code): void {
    $this->actingAs(canAnyUser($code))->get('/_test/can-any')->assertOk()->assertSee('opened');
})->with(['CE (the first key)' => 'CE', 'ML (the second key)' => 'ML', 'ADM (both keys)' => 'ADM']);

it('answers 403 to a user who holds none of the keys', function (): void {
    $this->actingAs(canAnyUser('OPS'))->get('/_test/can-any')->assertForbidden();
    $this->actingAs(canAnyUser('OPS'))->getJson('/_test/can-any')->assertForbidden();
});

it('answers 403 to a guest', function (): void {
    $this->get('/_test/can-any')->assertForbidden();
});

it('answers 403 when the route names no key, even to the admin', function (): void {
    $this->actingAs(canAnyUser('ADM'))->get('/_test/can-any-empty')->assertForbidden();
});

it('answers 403 for keys nobody holds', function (): void {
    $this->actingAs(canAnyUser('ADM'))->get('/_test/can-any-unknown')->assertForbidden();
});

it('asks the Gate, so an ability a module defines counts like a catalogue key', function (): void {
    Gate::define('wp09.test.ability', fn (User $user): bool => true);
    Route::get('/_test/can-any-gate', fn (): string => 'opened')->middleware('can_any:no.such.key,wp09.test.ability');

    $this->actingAs(canAnyUser('OPS'))->get('/_test/can-any-gate')->assertOk();
});
