<?php

declare(strict_types=1);

use App\Core\Http\InvalidListQuery;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Support\Facades\Route;

// Namespaced JSON translations (plan-WP-06 decision 14) and the web render of a bad list query (R6).

it('loads every lang/json namespace for PHP in both languages', function (): void {
    app()->setLocale('bn');
    expect(__('common.loading'))->toBe('লোড হচ্ছে');

    app()->setLocale('en');
    expect(__('common.loading'))->toBe('Loading');
});

it('keeps bn and en of every namespace on the same keys', function (): void {
    foreach (glob(base_path('lang/json/*'), GLOB_ONLYDIR) ?: [] as $folder) {
        $bn = json_decode((string) file_get_contents($folder.'/bn.json'), true, flags: JSON_THROW_ON_ERROR);
        $en = json_decode((string) file_get_contents($folder.'/en.json'), true, flags: JSON_THROW_ON_ERROR);

        expect(array_keys($bn))->toEqualCanonicalizing(array_keys($en));
    }
});

function uiListRoute(): void
{
    Route::middleware('web')->get('/_ui-test/list', fn () => throw InvalidListQuery::field('sort', 'Unknown sort field.'));
}

it('sends an Inertia visit back with a bilingual list error instead of a 422 modal (R6)', function (): void {
    uiListRoute();

    $this->from('/_ui-test/page')
        ->withUnencryptedCookie('locale', 'bn')
        ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
        ->get('/_ui-test/list')
        ->assertRedirect('/_ui-test/page')
        ->assertSessionHasErrors(['list' => 'তালিকার এই খোঁজ বা সাজানো চলবে না। ফিল্টার মুছে আবার চেষ্টা করুন।']);
});

it('keeps problem+json for API and plain requests (R6)', function (): void {
    uiListRoute();

    $this->getJson('/_ui-test/list')
        ->assertStatus(422)
        ->assertJsonPath('code', 'invalid_list_query');
});
