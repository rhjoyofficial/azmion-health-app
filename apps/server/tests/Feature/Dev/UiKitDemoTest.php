<?php

declare(strict_types=1);

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

// The gallery's live parts (plan-WP-06 decision 29, R6): the DataTable demo over the real
// setting_definitions table through the real ListQuery, and the live validation form.

beforeEach(function (): void {
    uiKitEnvironment('local', true, true);
    uiKitRegister();
    $this->withoutVite();

    foreach (['demo.alpha', 'demo.beta', 'other.gamma'] as $key) {
        DB::table('setting_definitions')->insert([
            'key' => $key, 'group' => explode('.', $key)[0], 'type' => 'text',
            'default_value' => json_encode('x', JSON_THROW_ON_ERROR),
            'scope_types' => '{global}', 'edit_permission' => 'settings.edit', 'takes_effect' => 'now',
            'is_sensitive' => false, 'description_en' => 'WP-06 demo test',
        ]);
    }
});

/** An Inertia partial visit of the demo table, as the DataTable sends it. */
function uiDemoVisit(string $query): TestResponse
{
    return test()->from('/dev/ui-kit')
        ->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
            'X-Inertia-Partial-Component' => 'dev/ui-kit',
            'X-Inertia-Partial-Data' => 'demoTable',
        ])
        ->get('/dev/ui-kit?'.$query);
}

it('pages the real setting definitions on the server, filtered and sorted', function (): void {
    $this->get('/dev/ui-kit?filter[group]=demo&sort=-key&limit=500')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('demoTable.meta.limit', 100)
            ->where('demoTable.meta.total', 2)
            ->where('demoTable.data.0.key', 'demo.beta')
            ->where('demoTable.data.1.key', 'demo.alpha')
            ->etc());
});

it('starts at the low-data page size when low data is on and the URL has no limit (R6 e)', function (): void {
    $this->get('/dev/ui-kit?low=1')
        ->assertInertia(fn (Assert $page) => $page->where('demoTable.meta.limit', 10)->etc());

    $this->get('/dev/ui-kit?low=1&limit=50')
        ->assertInertia(fn (Assert $page) => $page->where('demoTable.meta.limit', 50)->etc());

    $this->get('/dev/ui-kit')
        ->assertInertia(fn (Assert $page) => $page->where('demoTable.meta.limit', 20)->etc());
});

it('sends a bad sort back with the list error, not a 422 modal (R6)', function (): void {
    uiDemoVisit('sort=foo')
        ->assertRedirect('/dev/ui-kit')
        ->assertSessionHasErrors(['list' => __('common.errors.list_invalid')]);
});

it('sends an empty filter back with the list error too (R6)', function (): void {
    uiDemoVisit('filter%5Bq%5D=')
        ->assertRedirect('/dev/ui-kit')
        ->assertSessionHasErrors('list');
});

it('runs the live validation form and answers in the page language', function (): void {
    $this->from('/dev/ui-kit')
        ->withUnencryptedCookie('locale', 'bn')
        ->withSession(['_token' => 'demo'])
        ->post('/dev/ui-kit/validate', ['_token' => 'demo', 'phone' => '01712345678'])
        ->assertRedirect('/dev/ui-kit')
        ->assertSessionHasErrors(['name' => 'পুরো নাম দিন।']);
});

it('has no validation route when the locks are closed', function (): void {
    app()->detectEnvironment(fn (): string => 'production');

    $this->withSession(['_token' => 'demo'])
        ->post('/dev/ui-kit/validate', ['_token' => 'demo'])
        ->assertNotFound();
});
