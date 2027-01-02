<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Tests\Support\DutyFixtures as Duty;
use Tests\Support\FlowsFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RosterFixtures;

/* The duty desk in the doctor app (spec/05 lines 396 to 400): the same Actions as the page. */

beforeEach(function (): void {
    Queue::fake();
    $this->clock = Q::boot();
    $this->doctor = RosterFixtures::doctor(name: 'One');
    $this->shift = Q::shift($this->doctor);
    $this->login = Q::login($this->doctor);
    $this->booking = Q::inLine();
});

/** @param  array<string, string>  $headers */
function wp12b_g_app(User $user, string $method, string $path, array $headers = []): TestResponse
{
    $signedIn = Duty::app($user);
    app('auth')->forgetGuards();
    app()->forgetScopedInstances();

    return test()->json($method, "/api/v1{$path}", [], [...$signedIn, 'Idempotency-Key' => (string) Str::uuid(), ...$headers]);
}

it('gives a duty doctor two numbers, and the offer once there is one', function (): void {
    $queue = wp12b_g_app($this->login, 'GET', '/duty/queue')->assertOk();
    OpenApiAnswer::assertMatches('/duty/queue', 'get', $queue);
    expect($queue->json('data'))->toBe(['shift_ends_at' => '2027-01-15T11:00:00Z', 'availability' => 'available', 'waiting' => 1, 'doctors' => 1, 'offer' => null, 'patient' => null, 'line' => null]);

    $none = wp12b_g_app($this->login, 'GET', '/duty/offers/current')->assertOk();
    OpenApiAnswer::assertMatches('/duty/offers/current', 'get', $none);
    expect($none->json('data'))->toBeNull();

    Q::tick();
    $entryId = Q::entry($this->booking)->id;
    $offer = wp12b_g_app($this->login, 'GET', '/duty/offers/current')->assertOk();
    OpenApiAnswer::assertMatches('/duty/offers/current', 'get', $offer);
    expect($offer->json('data'))->toBe(['entry_id' => $entryId, 'mode' => 'video', 'entered_at' => '2027-01-15T06:00:00Z', 'offer_expires_at' => '2027-01-15T06:00:30Z'])
        ->and($offer->headers->get('Cache-Control'))->toContain('no-store');
});

it('says yes once for one key, and shows the patient', function (): void {
    Q::tick();
    $entryId = Q::entry($this->booking)->id;
    $key = ['Idempotency-Key' => (string) Str::uuid()];
    $yes = wp12b_g_app($this->login, 'POST', "/duty/offers/{$entryId}/accept", $key)->assertOk();
    OpenApiAnswer::assertMatches('/duty/offers/{entry}/accept', 'post', $yes);
    expect($yes->json('data'))->toMatchArray(['entry_id' => $entryId, 'booking_id' => $this->booking->id, 'mode' => 'video', 'label' => 'first', 'signs' => []])
        ->and(Q::state($this->booking)[1])->toBe('assigned')
        ->and(OfficeFixtures::reads($this->login))->toHaveCount(1);

    $queue = wp12b_g_app($this->login, 'GET', '/duty/queue')->assertOk();
    OpenApiAnswer::assertMatches('/duty/queue', 'get', $queue);
    expect($queue->json('data.patient.booking_id'))->toBe($this->booking->id)->and($queue->json('data.availability'))->toBe('busy');
});

it('says no, and refuses one second too late with offer_expired', function (): void {
    Q::tick();
    $entryId = Q::entry($this->booking)->id;
    $no = wp12b_g_app($this->login, 'POST', "/duty/offers/{$entryId}/decline")->assertNoContent();
    OpenApiAnswer::assertMatches('/duty/offers/{entry}/decline', 'post', $no);
    expect(Q::entry($this->booking)->declined_doctor_ids)->toBe([$this->doctor->id]);

    $late = wp12b_g_app($this->login, 'POST', "/duty/offers/{$entryId}/accept")->assertStatus(409);
    OpenApiAnswer::assertMatches('/duty/offers/{entry}/accept', 'post', $late);
    expect($late->json('code'))->toBe('offer_expired');
});

it('gives the supervisor the whole line, page by page', function (): void {
    $leader = Duty::leader($this->shift);
    Q::seats($this->shift, 'off');
    for ($i = 0; $i < 20; $i++) {
        $this->clock->advance('1 second');
        Q::inLine();
    }
    $first = wp12b_g_app($leader, 'GET', '/duty/queue')->assertOk();
    OpenApiAnswer::assertMatches('/duty/queue', 'get', $first);
    $cursor = $first->json('data.line.next_cursor');
    expect($first->json('data.line.rows'))->toHaveCount(20)->and($cursor)->toBeString()
        ->and($first->json('data.line.rows.0'))->toMatchArray(['entry_id' => Q::entry($this->booking)->id, 'state' => 'waiting', 'mode' => 'video', 'doctor_name' => null, 'needs_person' => true]);
    $second = wp12b_g_app($leader, 'GET', '/duty/queue?cursor='.urlencode((string) $cursor))->assertOk();
    expect($second->json('data.line.rows'))->toHaveCount(1)->and($second->json('data.line.next_cursor'))->toBeNull();

    $wrong = wp12b_g_app($leader, 'GET', '/duty/queue?cursor=nonsense')->assertStatus(422);
    OpenApiAnswer::assertMatches('/duty/queue', 'get', $wrong);
    expect($wrong->json('code'))->toBe('invalid_list_query');
});

it('is closed to another app, to whoever may not, and to a doctor of another shift', function (): void {
    Q::tick();
    $entryId = Q::entry($this->booking)->id;
    $patientApp = ['Authorization' => 'Bearer '.FlowsFixtures::bareToken($this->login, ['app:patient'])];
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/duty/queue', $patientApp)->assertForbidden();
    wp12b_g_app(Duty::leader($this->shift), 'GET', '/duty/offers/current')->assertForbidden();
    wp12b_g_app(Q::login(RosterFixtures::doctor()), 'POST', "/duty/offers/{$entryId}/accept")->assertNotFound();
    wp12b_g_app(Q::login(RosterFixtures::doctor()), 'POST', "/duty/offers/{$entryId}/decline")->assertNotFound();
    expect(DB::table('queue_entries')->where('id', $entryId)->value('status'))->toBe('offered');
});

it('has exactly these doors', function (): void {
    $found = [];
    foreach (Route::getRoutes() as $route) {
        // The dangerous values of a shift are doors of the Vault: VaultRoutesTest holds those.
        if (str_starts_with((string) $route->getName(), 'api.duty.') && ! str_starts_with((string) $route->getName(), 'api.duty.critical-alerts.')) {
            $found[$route->getName()] = array_values(array_diff($route->gatherMiddleware(), ['api', 'auth:sanctum', 'token-fresh', CheckAbilities::class.':app:doctor', 'consent-current', 'auth-page']));
        }
    }
    ksort($found);

    expect($found)->toBe([
        'api.duty.offers.accept' => ['can:doctor_portal.offers.respond', 'throttle:api', Idempotency::class],
        'api.duty.offers.current' => ['can:doctor_portal.offers.respond', 'throttle:api'],
        'api.duty.offers.decline' => ['can:doctor_portal.offers.respond', 'throttle:api', Idempotency::class],
        'api.duty.queue' => ['can:doctor_portal.queue.read_own', 'throttle:api'],
    ]);
});
