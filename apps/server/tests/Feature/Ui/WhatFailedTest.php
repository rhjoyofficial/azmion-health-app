<?php

declare(strict_types=1);

use App\Core\Settings\SettingsService;
use App\Http\Middleware\HandleInertiaRequests;
use App\Modules\Booking\Models\Booking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PayFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * Every failure says which request it is about. A browser follows the redirect after a write by itself, so a page of Inertia sees only
 * the last answer: a payment went through, the page behind it was over a limit, and "too many tries" was said about the payment.
 */

const WHAT_FAILED = 'X-Dorodi-Failed';

beforeEach(function (): void {
    $this->withoutVite();
    config(['app.debug' => false]);
});

/** As the client of Inertia asks. */
function whatVisit(string $method, string $url): TestResponse
{
    return test()->call($method, $url, server: [
        'HTTP_X_INERTIA' => 'true',
        'HTTP_X_INERTIA_VERSION' => (string) app(HandleInertiaRequests::class)->version(request()),
        'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
    ]);
}

it('names the page behind a write, not the write', function (int $status): void {
    Route::middleware('web')->post('/_what/write', fn () => redirect('/_what/page', 303));
    Route::middleware('web')->get('/_what/page', fn () => abort($status));

    whatVisit('POST', '/_what/write')->assertStatus(303)->assertHeaderMissing(WHAT_FAILED);
    whatVisit('GET', '/_what/page')->assertStatus($status)->assertHeader(WHAT_FAILED, 'GET');
})->with([401, 403, 404, 429, 500, 503]);

it('names the write when the write itself failed, wherever it failed', function (): void {
    Route::middleware('web')->put('/_what/write', fn () => abort(403));
    Route::middleware(['web', 'throttle:1,1'])->post('/_what/limited', fn () => 'ok');

    whatVisit('PUT', '/_what/write')->assertForbidden()->assertHeader(WHAT_FAILED, 'PUT');
    whatVisit('DELETE', '/_what/no-such-address')->assertNotFound()->assertHeader(WHAT_FAILED, 'DELETE');
    whatVisit('POST', '/_what/limited')->assertOk()->assertHeaderMissing(WHAT_FAILED);
    whatVisit('POST', '/_what/limited')->assertTooManyRequests()->assertHeader(WHAT_FAILED, 'POST');
    // Before any route: more than the server takes.
    test()->call('POST', '/_what/limited', server: ['HTTP_X_INERTIA' => 'true', 'CONTENT_LENGTH' => (string) PHP_INT_MAX])
        ->assertStatus(413)->assertHeader(WHAT_FAILED, 'POST');
    Event::listen(RouteMatched::class, fn () => throw new RuntimeException('boom'));
    whatVisit('PUT', '/_what/write')->assertStatus(500)->assertHeader(WHAT_FAILED, 'PUT');
});

it('says it to Inertia only', function (): void {
    $this->get('/no-such-page')->assertNotFound()->assertHeaderMissing(WHAT_FAILED);
    $this->getJson('/api/v1/no-such-thing')->assertNotFound()->assertHeaderMissing(WHAT_FAILED);
});

it('keeps a payment that went through apart from the limit of the page behind it', function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$user, $person] = BookingFixtures::signedUp();
    $booking = BookingFixtures::held($user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $here = "/app/people/{$person->id}/bookings/{$booking->id}";
    PeopleFixtures::web($user);
    PeopleFixtures::form('post', "{$here}/consent", ['consent' => true, 'version' => 1, 'shown_locale' => 'bn'])->assertSessionHasNoErrors()->assertStatus(303);
    // As many tries as were used by now: every page of this person is over the limit.
    DB::table('setting_definitions')->where('key', 'rate_limits.api')->update(['default_value' => json_encode([1, 1])]);
    app(SettingsService::class)->forget(['rate_limits.api']);

    // The wallet pays it all, so the answer is the page of the booking and not the page of the bank.
    PayFixtures::books();
    PayFixtures::wallet($user->id, 500);
    PeopleFixtures::form('post', "{$here}/pay", ['use_wallet' => true, 'total' => 0], $here)->assertStatus(303)->assertRedirect($here)->assertHeaderMissing(WHAT_FAILED);
    expect(Booking::query()->findOrFail($booking->id)->status)->toBe('confirmed');

    app()->forgetScopedInstances();
    whatVisit('GET', $here)->assertTooManyRequests()->assertHeader('Content-Type', 'application/problem+json')->assertHeader(WHAT_FAILED, 'GET');
});
