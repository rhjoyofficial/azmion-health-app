<?php

declare(strict_types=1);

use App\Core\Ui\EarlyFiles;
use Illuminate\Support\Facades\Vite;
use Tests\Support\SiteFixtures;

/*
 * A page behind the website names the list of its area in its head (NFR-03, resources/js/areas): else the phone asks for it after the
 * scripts, one round later. That the page finds itself in this list is proven in resources/js/app-pages.test.ts.
 */

/** Adds the page of the sign-in and the lists of the areas to the build of the tests. */
function wp15cBuildWithLists(string $mark, string ...$areas): void
{
    SiteFixtures::boot();
    SiteFixtures::build($mark);
    $path = public_path('build/manifest.json');
    $manifest = json_decode((string) file_get_contents($path), true);
    $signIn = 'resources/js/pages/patient/auth/sign-in.tsx';
    $manifest[$signIn] = ['file' => 'assets/sign-in.js', 'src' => $signIn, 'isEntry' => true];
    $manifest['resources/js/work-areas.ts'] = ['file' => 'assets/work-areas.js', 'isDynamicEntry' => true];
    foreach ($areas as $area) {
        $manifest["resources/js/areas/{$area}.ts"] = ['file' => "assets/list-{$area}.js", 'isDynamicEntry' => true];
    }
    file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR));
}

it('names the list of the area of a page once, with the scripts, and none on the website', function (): void {
    SiteFixtures::content();
    wp15cBuildWithLists('area-lists', 'patient', 'console', 'admin', 'dev');
    $signIn = (string) $this->get('/app/sign-in')->assertOk()->getContent();

    expect(substr_count($signIn, '<link rel="modulepreload" as="script" href="/build/assets/list-patient.js">'))->toBe(1)
        ->and(substr_count($signIn, '/assets/list-'))->toBe(1)
        ->and((string) $this->get('/bn')->assertOk()->getContent())->not->toContain('/assets/list-');
});

it('opens a page when the build does not name the list of its area', function (): void {
    wp15cBuildWithLists('area-no-lists', 'console');

    expect((string) $this->get('/app/sign-in')->assertOk()->getContent())->not->toContain('/assets/list-');
});

it('knows the area of every page', function (string $page, string $area): void {
    wp15cBuildWithLists('area-names', 'patient', 'console', 'admin', 'dev');

    expect(EarlyFiles::listOfArea($page))->toBe($area === '' ? '' : Vite::asset("resources/js/areas/{$area}.ts"));
})->with([
    ['patient/payments/pay', 'patient'], ['console/home', 'console'], ['admin/reviews/notes', 'admin'],
    ['shared/notices/admin', 'admin'], ['shared/support/console', 'console'], ['shared/complaints/patient-one', 'patient'],
    ['website/freeze', 'patient'], ['website/number-move-object', 'patient'], ['dev/messages', 'dev'], ['error', ''],
]);
