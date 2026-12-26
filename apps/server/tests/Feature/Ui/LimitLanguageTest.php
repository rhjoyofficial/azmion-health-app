<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Testing\TestResponse;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;

/*
 * Walk of 26 Dec, L3: the words of a limit came in the default language on an English page. `throttle` and `auth` stand in Laravel's
 * list of priorities and run before everything that does not, so the language of the page was not set yet. It is set before both.
 */

beforeEach(function (): void {
    VaultFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->vault = "/app/people/{$this->person->id}/vault";
});

/** The second call of a limit of one, as the page sends it. */
function lilRefused(string $method, string $url, string $limit, ?string $cookie): TestResponse
{
    MoveFixtures::setting("rate_limits.{$limit}", [1, 60]);
    PeopleFixtures::web(test()->user);
    $call = function () use ($method, $url, $cookie): TestResponse {
        app()->forgetScopedInstances();
        // The language of a process that has just started: the one of the config, never the one of the request before.
        app()->setLocale(config('app.locale'));
        if ($cookie !== null) {
            test()->withUnencryptedCookie('locale', $cookie);
        }

        // Without this the JSON calls of a test send no cookie.
        return test()->withCredentials()->json($method, $url);
    };
    $call();

    return $call()->assertStatus(429);
}

it('says that a limit is reached in the language of the page', function (string $method, string $path, string $limit, string $locale): void {
    config(['app.locale' => $locale === 'en' ? 'bn' : 'en']);

    expect(lilRefused($method, $this->vault.$path, $limit, $locale)->json('title'))
        ->toBe(str_replace('{m}', '60', __('auth_errors.too_many_attempts', [], $locale)));
})->with([
    'an upload that is opened' => ['POST', '/uploads', 'upload'],
    'a page of an upload' => ['POST', '/uploads/0198c5a0-0000-7000-8000-000000000001/pages', 'upload_pages'],
    'the search for a doctor' => ['GET', '/shares/doctors', 'api'],
    'a page that is opened' => ['GET', '/timeline', 'api'],
])->with(['en', 'bn']);

it('takes the language the person has chosen when the browser names none', function (): void {
    config(['app.locale' => 'bn']);
    User::query()->whereKey($this->user->id)->update(['locale' => 'en', 'ui_chosen' => '{locale}']);
    $this->user->refresh();

    expect(lilRefused('POST', "{$this->vault}/uploads", 'upload', null)->json('title'))->toBe(str_replace('{m}', '60', __('auth_errors.too_many_attempts', [], 'en')));
});
