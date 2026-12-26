<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Core\Http\Models\IdempotencyKey;
use App\Core\Time\TestClock;
use App\Models\User;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/*
 * A web form that is refused is not answered with a 4xx: the browser is sent back (303) and the words lie in the session.
 * That is a refusal like any other (spec/05 1.6): its key is free again, or the corrected form would get the old no.
 */

const IDEM_WEB_KEY = '0193b3a0-7c4e-7a1b-9c3d-0000000000f1';

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    $this->seed(SettingDefinitionSeeder::class);
    $runs = $this->runs = new stdClass;
    $runs->count = 0;

    Route::middleware(['web', 'auth', Idempotency::class])->post('/_test/idem-form/{how}', function (Request $request, string $how) use ($runs) {
        $runs->count++;
        // The first run is refused; what was missing is there at the second.
        if ($runs->count === 1) {
            match ($how) {
                'validation' => throw ValidationException::withMessages(['name' => 'Missing.']),
                'validation-bag' => throw ValidationException::withMessages(['name' => 'Missing.'])->errorBag('other'),
                default => null,
            };
            $back = redirect()->back(303);

            return match ($how) {
                'errors' => $back->withErrors(['documents.nid' => 'Missing.']),
                'errors-bag' => $back->withErrors(['name' => 'Missing.'], 'other'),
                'wordless' => $back->withErrors(['expired' => '']),
                'problem' => $back->with('auth_problem', ['code' => 'step_up_required', 'minutes' => null]),
            };
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Sent']);

        return redirect()->back(303);
    });
    Route::middleware(['web', 'auth', Idempotency::class])->post('/_test/idem-sent', function (Request $request) use ($runs) {
        $runs->count++;
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Sent']);

        return redirect()->back(303)->with('status', 'sent')->withErrors([]);
    });
    Route::middleware(['auth', Idempotency::class])->post('/_test/idem-no-session', function () use ($runs) {
        $runs->count++;

        return redirect('/elsewhere', 303);
    });
    $this->actingAs(User::factory()->create());
});

/** @return TestResponse<Response> */
function idemWebPost(string $uri, string $key = IDEM_WEB_KEY): TestResponse
{
    return test()->from('/form')->withHeaders(['X-Inertia' => 'true', 'Idempotency-Key' => $key])->post($uri, ['consent' => true]);
}

it('does the work when a refused form comes again with the same key', function (string $how): void {
    idemWebPost("/_test/idem-form/{$how}")->assertRedirect('/form');
    expect(IdempotencyKey::query()->count())->toBe(0);

    // The answer was lost on the way: the page was not opened in between.
    idemWebPost("/_test/idem-form/{$how}")->assertStatus(303)->assertHeaderMissing(Idempotency::REPLAYED_HEADER);
    idemWebPost("/_test/idem-form/{$how}")->assertStatus(303)->assertHeader(Idempotency::REPLAYED_HEADER, 'true');

    expect($this->runs->count)->toBe(2)
        ->and(IdempotencyKey::query()->sole()->response_status)->toBe(303);
})->with(['errors', 'errors-bag', 'wordless', 'validation', 'validation-bag', 'problem']);

it('keeps a success with its notice, and answers it again without a second run', function (): void {
    idemWebPost('/_test/idem-sent')->assertStatus(303)->assertHeaderMissing(Idempotency::REPLAYED_HEADER);
    idemWebPost('/_test/idem-sent')->assertStatus(303)->assertHeader(Idempotency::REPLAYED_HEADER, 'true');

    expect($this->runs->count)->toBe(1);
});

it('keeps a success although the words of an earlier refusal still lie in the session', function (): void {
    idemWebPost('/_test/idem-form/errors');
    // No page was opened since, so the session still holds the errors of the answer before this one.
    idemWebPost('/_test/idem-sent', '0193b3a0-7c4e-7a1b-9c3d-0000000000f2')->assertStatus(303);
    idemWebPost('/_test/idem-sent', '0193b3a0-7c4e-7a1b-9c3d-0000000000f2')->assertHeader(Idempotency::REPLAYED_HEADER, 'true');

    expect($this->runs->count)->toBe(2);
});

it('keeps every answer below 400 of a route without a session, as before', function (): void {
    idemWebPost('/_test/idem-no-session')->assertStatus(303);
    idemWebPost('/_test/idem-no-session')->assertStatus(303)->assertHeader(Idempotency::REPLAYED_HEADER, 'true');

    expect($this->runs->count)->toBe(1);
});
