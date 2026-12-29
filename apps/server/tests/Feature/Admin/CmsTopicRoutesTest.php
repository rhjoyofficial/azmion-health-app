<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Tests\Support\SettingsFixtures;

/* plan-WP-10 decision 22a: the five topic routes stand from round 1, guarded exactly like the CMS they belong to. */

const CMS_TOPIC_ROUTES = [
    'admin.cms.topics' => ['GET', 'admin/cms/topics'],
    'admin.cms.topics.store' => ['POST', 'admin/cms/topics'],
    'admin.cms.topics.update' => ['PATCH', 'admin/cms/topics/{topic}'],
    'admin.cms.topics.destroy' => ['DELETE', 'admin/cms/topics/{topic}'],
    'admin.cms.entries.topics' => ['PUT', 'admin/cms/entries/{entry}/topics'],
];

it('has the route with the guards of the CMS list page', function (string $name): void {
    [$method, $uri] = CMS_TOPIC_ROUTES[$name];
    $route = Route::getRoutes()->getByName($name);

    expect($route)->not->toBeNull()
        ->and($route->methods()[0])->toBe($method)
        ->and($route->uri())->toBe($uri)
        ->and($route->gatherMiddleware())->toBe(Route::getRoutes()->getByName('admin.cms.pages')->gatherMiddleware())
        ->and($route->defaults['surface'] ?? null)->toBe('admin');
})->with(array_keys(CMS_TOPIC_ROUTES));

it('refuses a guest and a login without the key before anything is read', function (): void {
    SettingsFixtures::bootRoutes();
    $id = '0193b6f2-7c1a-7000-8000-000000000001';

    $this->getJson('/admin/cms/topics')->assertUnauthorized();
    SettingsFixtures::adminLogin(['OPS']);
    $this->getJson('/admin/cms/topics')->assertForbidden();
    $this->deleteJson("/admin/cms/topics/{$id}")->assertForbidden();
    $this->putJson("/admin/cms/entries/{$id}/topics")->assertForbidden();
});

it('takes ids only, never a free text, in the address', function (): void {
    SettingsFixtures::bootRoutes();
    SettingsFixtures::adminLogin(['ADM']);

    $this->patchJson('/admin/cms/topics/first')->assertNotFound();
    $this->withHeaders(SettingsFixtures::inertia())->get('/admin/cms/topics')->assertOk();
});
