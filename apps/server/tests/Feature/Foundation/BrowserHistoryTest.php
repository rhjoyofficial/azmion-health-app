<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Foundation\SignIn\Surface;
use Tests\Support\FlowsFixtures;

/*
 * The Back button on a shared PC (review RW8E2, H3): Inertia keeps the props of every page in the history of the browser
 * and draws them again without asking the server. So every page is stored encrypted, and whoever stands before a sign-in
 * page has no key to the pages before it: a sign-out throws the key away, and so does the sign-in page itself, for a
 * session that ended without a sign-out.
 */

beforeEach(function (): void {
    FlowsFixtures::boot();
});

/** @return array<string, mixed> the page object the browser gets */
function bh_page(string $path): array
{
    $page = test()->get($path)->assertOk()->viewData('page');

    return is_array($page) ? $page : [];
}

it('stores every page of a signed-in person encrypted', function (Closure $login, Surface $surface, array $paths): void {
    /** @var User $user */
    $user = $login();
    $this->actingAs($user)->withSession(FlowsFixtures::webSession($user, $surface));

    foreach ($paths as $path) {
        expect(bh_page($path)['encryptHistory'] ?? null)->toBeTrue($path);
    }
})->with([
    'patient' => [fn (): User => FlowsFixtures::patient(), Surface::PatientWeb, ['/app', '/app/account', '/app/family']],
    'doctor' => [fn (): User => FlowsFixtures::login(['DOC']), Surface::Console, ['/console']],
    'admin' => [fn (): User => FlowsFixtures::login(['ADM']), Surface::Admin, ['/admin', '/admin/staff', '/admin/settings']],
]);

it('throws the key away on the sign-in page, whichever way the session ended', function (string $surface): void {
    $page = bh_page("/{$surface}/sign-in");

    expect($page['clearHistory'] ?? null)->toBeTrue()
        ->and($page['encryptHistory'] ?? null)->toBeTrue();
})->with(['app', 'console', 'admin']);

it('keeps the key inside a visit: no page of a signed-in person throws it away', function (): void {
    $patient = FlowsFixtures::patient();
    $this->actingAs($patient)->withSession(FlowsFixtures::webSession($patient, Surface::PatientWeb));

    expect(bh_page('/app/account')['clearHistory'] ?? false)->toBeFalse();
});
