<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/*
 * StaleWrite (shared base of WP-08 and WP-09, piece 6; plan-WP-09 decision 53, plan-WP-08 decision 8): the one
 * answer to every stale save. One problem code (`stale_write`), one set of words in both languages.
 * - 412 when the version came in the If-Match header (spec/05 1.4: "If-Match ETag does not match");
 * - 409 when it came as the `version` field of a form;
 * - an Inertia form gets the 409 with X-Inertia-Redirect to the page it came from: the client visits that page
 *   again (the fresh values), and the page has the words in `errors.stale_write` and as an error toast.
 */

const STALE_WRITE_EN = 'Someone else changed this. Reload and try again.';
const STALE_WRITE_BN = 'অন্য কেউ এটি পরিবর্তন করেছেন। আবার লোড করে চেষ্টা করুন।';

function staleWriteRoutes(): void
{
    Route::middleware('web')->patch('/_stale/save', fn () => throw new StaleWrite);
    Route::middleware('web')->get('/_stale/page', fn () => Inertia::render('error', ['status' => 200]));
    Route::middleware('api')->patch('/api/v1/_stale/save', fn () => throw new StaleWrite);
}

/** @return array<string, string> the headers of an Inertia visit */
function staleWriteInertia(): array
{
    return ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())];
}

beforeEach(function (): void {
    staleWriteRoutes();
});

it('has one code and one set of words, in both languages', function (): void {
    expect(StaleWrite::CODE)->toBe('stale_write');

    app()->setLocale('en');
    expect(__(StaleWrite::WORDS))->toBe(STALE_WRITE_EN);
    app()->setLocale('bn');
    expect(__(StaleWrite::WORDS))->toBe(STALE_WRITE_BN);
});

it('answers an API save that sent If-Match with 412 stale_write', function (): void {
    // An /api/v1 answer speaks the language of Accept-Language (plan-WP-07 decision 42, SetApiLocale; Bangla without it).
    $this->patchJson('/api/v1/_stale/save', [], ['If-Match' => 'W/"0123"', 'Accept-Language' => 'en'])
        ->assertStatus(412)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'stale_write')
        ->assertJsonPath('status', 412)
        ->assertJsonPath('title', STALE_WRITE_EN)
        ->assertJsonPath('instance', '/api/v1/_stale/save');

    $this->patchJson('/api/v1/_stale/save', [], ['If-Match' => 'W/"0123"'])
        ->assertStatus(412)
        ->assertJsonPath('title', STALE_WRITE_BN);
});

it('answers a save that sent the version as a field with 409 stale_write', function (): void {
    $this->patchJson('/api/v1/_stale/save', ['version' => 'W/"0123"'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'stale_write')
        ->assertJsonPath('status', 409);

    // A plain web request (no Inertia, no JSON asked for) gets the same problem, never an HTML error page.
    $this->patch('/_stale/save', ['version' => 'W/"0123"'])
        ->assertStatus(409)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'stale_write');
});

it('speaks the language of the request', function (): void {
    $this->withUnencryptedCookie('locale', 'bn')
        ->patch('/_stale/save')
        ->assertStatus(409)
        ->assertJsonPath('title', STALE_WRITE_BN)
        ->assertJsonPath('detail', STALE_WRITE_BN);

    $this->withUnencryptedCookie('locale', 'en')
        ->patch('/_stale/save')
        ->assertStatus(409)
        ->assertJsonPath('title', STALE_WRITE_EN);
});

it('sends an Inertia form back to its page with 409, and the page then has the words', function (): void {
    $answer = $this->from('/_stale/page')
        ->withUnencryptedCookie('locale', 'en')
        ->withHeaders(staleWriteInertia())
        ->patch('/_stale/save', ['version' => 'W/"0123"']);

    $answer->assertStatus(409)
        ->assertHeader('X-Inertia-Redirect', url('/_stale/page'))
        ->assertHeaderMissing('X-Inertia')
        ->assertHeaderMissing('X-Inertia-Location')
        ->assertJsonPath('code', 'stale_write');

    // What the client does next: it visits the page again. That page carries the error for the form and the toast.
    // (No assertSessionHasErrors() in between: it starts the test session a second time, and with JSON session
    // serialisation the next request then reads the error bag as empty. A real request loads the session once.)
    $page = $this->withHeaders(staleWriteInertia())->get('/_stale/page');

    $page->assertOk()
        ->assertHeader('X-Inertia', 'true')
        ->assertJsonPath('props.errors.stale_write', STALE_WRITE_EN)
        ->assertJsonPath('flash.toast.type', 'error')
        ->assertJsonPath('flash.toast.message', STALE_WRITE_EN);

    // Once: the page after that is clean again.
    $this->withHeaders(staleWriteInertia())->get('/_stale/page')
        ->assertOk()
        ->assertJsonMissingPath('props.errors.stale_write')
        ->assertJsonMissingPath('flash.toast');
});

it('never sends an Inertia form to another site', function (string $referer): void {
    $this->withHeaders([...staleWriteInertia(), 'Referer' => $referer])
        ->patch('/_stale/save')
        ->assertStatus(409)
        ->assertHeaderMissing('X-Inertia-Redirect')
        ->assertJsonPath('code', 'stale_write');
})->with([
    'another host' => ['https://evil.example/admin'],
    'a host that only starts like ours' => ['http://localhost.evil.example/admin'],
    'userinfo before another host' => ['http://localhost@evil.example/admin'],
    'a backslash trick' => ['http://evil.example\\@localhost/admin'],
    // These four are bare paths, which are read on this host. Only the check for a backslash or a control character stops
    // them (a browser reads a backslash as a slash, so slash and backslash is "//host", another site).
    'a path with a backslash, which a browser reads as another host' => ['/\\evil.example/admin'],
    'a path with a tab in it' => ["/admin\t/roles"],
    'a path with a control character in it' => ["/admin\x01/roles"],
    'a path with a delete character in it' => ["/admin\x7F/roles"],
]);

it('gives other stale-save exceptions the same answer through StaleWrite::response()', function (): void {
    Route::middleware('web')->patch('/_stale/version-number', fn () => StaleWrite::response(request()));

    $this->withUnencryptedCookie('locale', 'en')
        ->patch('/_stale/version-number')
        ->assertStatus(409)
        ->assertJsonPath('code', 'stale_write')
        ->assertJsonPath('title', STALE_WRITE_EN);
});

it('is an expected refusal, never an error report', function (): void {
    expect(new StaleWrite)->toBeInstanceOf(ShouldntReport::class)
        ->and((new StaleWrite)->getMessage())->toBe('stale_write');
});
