<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\FlowsFixtures;

// Verifier round 2, N1 (plan-WP-07 decisions 7 and 38: enumeration needs the SIM). "Forgot PIN?" must not tell whether
// a number has a patient account: a registered and an unregistered number get the same status, body, headers, page
// props and the same database statements over the WHOLE sequence, from the first wrong code to the lock answer.
// The two kinds run side by side, each from its own address, so even the per-address counters can be compared.

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

/** Two fresh numbers with the same last three digits (the page shows a mask of them): [registered, unregistered]. */
function n1Phones(): array
{
    $tail = (string) random_int(100, 999);
    $registered = '+88017'.random_int(10000, 99999).$tail;
    $unregistered = '+88018'.random_int(10000, 99999).$tail;
    FlowsFixtures::person(FlowsFixtures::login(['PAT'], phone: $registered));

    return ['registered' => $registered, 'unregistered' => $unregistered];
}

/** What a caller sees: status, body and every header but the ones that differ per request by nature. */
function n1Seen(TestResponse $answer): array
{
    $headers = collect($answer->headers->all())->except(['date', 'set-cookie', 'x-request-id', 'location'])->all();
    ksort($headers);

    return ['status' => $answer->status(), 'body' => $answer->getContent(), 'headers' => $headers];
}

/**
 * One whole forgot-PIN round for a third number first, so the caches a running server already holds (the settings
 * read by the limiters and the code check) are warm before any statement is counted.
 */
function n1WarmUp(): void
{
    $phone = FlowsFixtures::phone();
    test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])->postJson('/api/v1/auth/otp/request', ['phone' => $phone, 'purpose' => 'pin_reset']);
    test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])->postJson('/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => '000000', 'purpose' => 'pin_reset']);
}

/** The statements one request ran, without their values: the timing shape of the request. */
function n1Statements(Closure $request): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $answer = $request();
    } finally {
        $statements = array_map(fn (array $q): string => (string) preg_replace('/\s+/', ' ', $q['query']), DB::getQueryLog());
        DB::disableQueryLog();
    }

    return [$answer, $statements];
}

it('answers the forgot-PIN code check the same for a registered and an unregistered number, first wrong code to the lock (API)', function (): void {
    $seen = [];
    $shape = [];
    n1WarmUp();
    foreach (n1Phones() as $kind => $phone) {
        $from = ['REMOTE_ADDR' => $kind === 'registered' ? '203.0.113.10' : '203.0.113.20'];
        $seen[$kind][] = n1Seen($this->withServerVariables($from)->postJson('/api/v1/auth/otp/request', ['phone' => $phone, 'purpose' => 'pin_reset']));
        $wrong = FlowsFixtures::code($phone) === '000000' ? '111111' : '000000';
        for ($try = 1; $try <= 8; $try++) {
            [$answer, $statements] = n1Statements(fn () => $this->withServerVariables($from)
                ->postJson('/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => $wrong, 'purpose' => 'pin_reset']));
            $seen[$kind][] = n1Seen($answer);
            $shape[$kind][] = $statements;
        }
    }

    expect($seen['unregistered'])->toBe($seen['registered'])
        ->and($shape['unregistered'])->toBe($shape['registered'])
        // The sequence really reaches the lock answer, and the count of tries is shown to both or to neither.
        ->and(array_column($seen['registered'], 'status'))->toBe([202, 422, 422, 422, 422, 422, 429, 429, 429])
        ->and(json_decode($seen['unregistered'][1]['body'], true)['tries_left'] ?? null)->toBe(json_decode($seen['registered'][1]['body'], true)['tries_left'] ?? null);
});

it('shows the forgot-PIN page the same for a registered and an unregistered number, first wrong code to the lock (web)', function (): void {
    $seen = [];
    $shape = [];
    n1WarmUp();
    // One web round for a third number too: the test process builds the web route's controller once, on its first
    // call, and since plan-WP-09 decision 5b every settings read inside the RefreshDatabase transaction is a statement.
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.98'])->post('/app/pin/forgot/code', ['phone' => FlowsFixtures::phone()]);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.98'])->post('/app/pin/forgot/verify', ['code' => '000000'], ['X-Inertia' => 'true']);
    foreach (n1Phones() as $kind => $phone) {
        $this->flushSession();
        $from = ['REMOTE_ADDR' => $kind === 'registered' ? '203.0.113.30' : '203.0.113.40'];
        $page = fn (): array => (function (TestResponse $answer): array {
            // As the browser receives them: plain JSON values.
            $props = json_decode((string) json_encode($answer->viewData('page')['props']), true);

            return ['status' => $answer->status(), 'props' => $props];
        })($this->withServerVariables($from)->get('/app/pin/forgot'));

        $seen[$kind][] = n1Seen($this->withServerVariables($from)->post('/app/pin/forgot/code', ['phone' => $phone]));
        $seen[$kind][] = $page();
        $wrong = FlowsFixtures::code($phone) === '000000' ? '111111' : '000000';
        for ($try = 1; $try <= 8; $try++) {
            // As the page posts it: an Inertia visit, answered by a redirect back with the problem for the page.
            [$answer, $statements] = n1Statements(fn () => $this->withServerVariables($from)
                ->post('/app/pin/forgot/verify', ['code' => $wrong], ['X-Inertia' => 'true']));
            $seen[$kind][] = n1Seen($answer);
            $shape[$kind][] = $statements;
            $seen[$kind][] = $page();
        }
    }

    expect($seen['unregistered'])->toBe($seen['registered'])
        ->and($shape['unregistered'])->toBe($shape['registered'])
        ->and($seen['registered'][1]['props']['step'])->toBe('code')
        ->and($seen['registered'][3]['props']['problem']['code'])->toBe('code_invalid')
        ->and($seen['unregistered'][3]['props']['problem'])->toBe($seen['registered'][3]['props']['problem']);
});

it('never lets the stand-in code of an unregistered number pass, and sends it nowhere', function (): void {
    $phone = n1Phones()['unregistered'];
    $this->postJson('/api/v1/auth/otp/request', ['phone' => $phone, 'purpose' => 'pin_reset'])->assertStatus(202);

    // No SMS to a number without an account; whatever is stored for it, no 6-digit code opens a PIN reset.
    expect(FlowsFixtures::code($phone))->toBeNull()
        ->and(DB::table('auth_tickets')->count())->toBe(0);
    $this->postJson('/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => '123456', 'purpose' => 'pin_reset'])
        ->assertStatus(422)->assertJsonPath('code', 'code_invalid');
    expect(DB::table('auth_tickets')->count())->toBe(0);
});
