<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Foundation\Models\UserTwoFactor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;

// plan-WP-07 decision 7, R3, R5 at the HTTP level: the same status, body and headers (rate-limit headers included)
// for an existing, missing, locked and wrong-kind account (X-RateLimit-Remaining counts per address, not per account, so
// it is left out of the comparison); failures are committed before the error answers.

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

/** Make the account case behind a fresh phone; returns the phone. */
function enumHttpAccount(string $case, string $kind): string
{
    $phone = FlowsFixtures::phone();
    $role = ['patient' => 'PAT', 'doctor' => 'DOC', 'staff' => 'OPS'][$kind];
    $other = $kind === 'patient' ? 'OPS' : 'PAT';
    match ($case) {
        'existing' => FlowsFixtures::login([$role], phone: $phone),
        'locked' => FlowsFixtures::login([$role], phone: $phone)->forceFill(['status' => 'locked'])->save(),
        'wrong kind' => FlowsFixtures::login([$other], phone: $phone),
        'missing' => null,
    };

    return $phone;
}

/** What a caller sees: status, body, and every header but the ones that differ per request by nature. */
function enumHttpSeen(TestResponse $answer): array
{
    $headers = collect($answer->headers->all())->except(['date', 'set-cookie', 'x-request-id', 'x-ratelimit-remaining'])->map(fn ($v) => $v)->all();
    ksort($headers);

    return [$answer->status(), $answer->getContent(), $headers];
}

it('answers a code request the same for every account case: status, body and headers (R3)', function (string $endpoint, string $kind, array $body): void {
    $seen = [];
    foreach (['existing', 'missing', 'locked', 'wrong kind'] as $case) {
        $phone = enumHttpAccount($case, $kind);
        $answer = str_starts_with($endpoint, '/api')
            ? $this->postJson($endpoint, ['phone' => $phone] + $body)
            : $this->post($endpoint, ['phone' => $phone] + $body);
        $seen[$case] = enumHttpSeen($answer);
        $this->flushSession();
    }

    expect(array_unique(array_map(serialize(...), $seen)))->toHaveCount(1, json_encode($seen));
})->with([
    'patient app' => ['/api/v1/auth/otp/request', 'patient', []],
    'doctor app' => ['/api/v1/auth/otp/request', 'doctor', ['app' => 'doctor']],
    'patient web' => ['/app/sign-in/code', 'patient', []],
    'console' => ['/console/sign-in/code', 'doctor', []],
    'admin' => ['/admin/sign-in/code', 'staff', []],
]);

it('answers a wrong code the same on the staff side for every account case, tries left never shown (R3)', function (string $endpoint, string $kind, array $body): void {
    $seen = [];
    foreach (['existing', 'missing', 'locked', 'wrong kind'] as $case) {
        $phone = enumHttpAccount($case, $kind);
        $this->postJson('/api/v1/auth/otp/request', ['phone' => $phone] + $body);
        $wrong = FlowsFixtures::code($phone) === '000000' ? '111111' : '000000';
        $seen[$case] = enumHttpSeen($this->postJson($endpoint, ['phone' => $phone, 'code' => $wrong]));
    }

    expect(array_unique(array_map(serialize(...), $seen)))->toHaveCount(1, json_encode($seen))
        ->and($seen['existing'][0])->toBe(422)
        ->and(json_decode($seen['existing'][1], true)['code'])->toBe('code_invalid')
        ->and(json_decode($seen['existing'][1], true)['tries_left'] ?? null)->toBeNull();
})->with([
    'doctor app' => ['/api/v1/auth/staff/otp/verify', 'doctor', ['app' => 'doctor']],
]);

it('sends rate-limit headers on the public sign-in routes and a 429 problem with Retry-After over the limit (R3)', function (): void {
    $limit = null;
    $answer = null;
    for ($i = 0; $i < 200; $i++) {
        $answer = $this->postJson('/api/v1/auth/otp/request', ['phone' => FlowsFixtures::phone()]);
        $limit ??= $answer->headers->get('X-RateLimit-Limit');
        if ($answer->status() === 429) {
            break;
        }
    }

    expect($limit)->not->toBeNull()
        ->and($answer?->status())->toBe(429)
        ->and($answer?->headers->get('Retry-After'))->not->toBeNull()
        ->and($answer?->headers->get('Content-Type'))->toBe('application/problem+json')
        ->and($answer?->json('code'))->toBe('too_many_attempts')
        ->and($answer?->json('retry_after_seconds'))->toBeInt();
});

it('six wrong PINs over HTTP: five pin_invalid, then pin_locked 423, every failure committed and the right PIN refused while locked (R5)', function (): void {
    $user = FlowsFixtures::patient();
    $phone = (string) $user->phone_enc;
    $codes = [];

    for ($i = 1; $i <= 6; $i++) {
        $this->postJson('/api/v1/auth/otp/request', ['phone' => $phone]);
        $ticket = (string) $this->postJson('/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => FlowsFixtures::code($phone)])->json('ticket');
        $answer = $this->postJson('/api/v1/auth/pin/verify', ['ticket' => $ticket, 'pin' => '000999']);
        $codes[] = [$answer->status(), $answer->json('code')];
        $this->clock->advance('PT31S');
        Cache::flush();
    }

    expect(array_slice($codes, 0, 5))->toBe(array_fill(0, 5, [422, 'pin_invalid']))
        ->and($codes[5][0])->toBe(423)
        ->and($codes[5][1])->toBe('pin_locked')
        ->and(FactorsFixtures::events($user, 'pin_failed'))->toHaveCount(5)
        ->and($user->refresh()->pin_locked_until)->not->toBeNull();

    $this->postJson('/api/v1/auth/otp/request', ['phone' => $phone]);
    $ticket = (string) $this->postJson('/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => FlowsFixtures::code($phone)])->json('ticket');
    $this->postJson('/api/v1/auth/pin/verify', ['ticket' => $ticket, 'pin' => FlowsFixtures::PIN])
        ->assertStatus(423)->assertJsonPath('code', 'pin_locked')->assertJsonMissingPath('token');
});

it('the web wrong PIN answers pin_invalid with no tries count on any surface, and the counted failure stays (R3, R5)', function (string $prefix, array $roles): void {
    $user = $prefix === 'app' ? FlowsFixtures::patient() : FlowsFixtures::login($roles);
    $phone = (string) $user->phone_enc;
    $this->post("/{$prefix}/sign-in/code", ['phone' => $phone]);
    $this->post("/{$prefix}/sign-in/verify", ['code' => FlowsFixtures::code($phone)])->assertRedirect("/{$prefix}/sign-in/second-step");

    $answer = $this->post("/{$prefix}/sign-in/second-step", ['pin' => '000999'], ['X-Inertia' => 'true'])->assertStatus(303);

    $flash = session('auth_problem');
    expect($flash['code'])->toBe('pin_invalid')
        ->and($flash['triesLeft'] ?? null)->toBeNull()
        ->and(FactorsFixtures::events($user, 'pin_failed'))->toHaveCount(1);
    $this->assertGuest();
})->with([
    'patient web' => ['app', ['PAT']],
    'console' => ['console', ['DOC']],
    'admin' => ['admin', ['OPS']],
]);

it('no answer, page or log line carries a code, a PIN, a ticket or a full phone (R3)', function (): void {
    $user = FlowsFixtures::patient();
    $phone = (string) $user->phone_enc;

    $sent = $this->postJson('/api/v1/auth/otp/request', ['phone' => $phone]);
    $code = (string) FlowsFixtures::code($phone);
    $verified = $this->postJson('/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => $code]);
    $ticket = (string) $verified->json('ticket');

    foreach ([$sent->getContent(), json_encode(collect($verified->json())->except('ticket')->all())] as $body) {
        expect((string) $body)->not->toContain($code)->not->toContain($phone)->not->toContain(substr($phone, 4));
    }
    $page = $this->post('/app/sign-in/code', ['phone' => $phone]);
    $shown = $this->get('/app/sign-in');
    expect((string) $shown->getContent())->not->toContain(substr($phone, 4))
        ->and(json_encode($shown->viewData('page')))->not->toContain($ticket)->not->toContain(FlowsFixtures::PIN);
    expect(collect(DB::select('SELECT row_to_json(a)::text AS j FROM audit_logs a'))->pluck('j')->implode("\n"))->not->toContain($code)->not->toContain($ticket)->not->toContain(substr($phone, 4));
});

it('a patient without a two-factor row still meets the PIN (no row reads as two-step on)', function (): void {
    $user = FlowsFixtures::patient();
    UserTwoFactor::query()->where('user_id', $user->id)->delete();

    expect(FlowsFixtures::apiSignIn($user, pin: null)->json('next_step'))->toBe('second_step');
    expect(User::query()->find($user->id)?->status)->toBe('active');
});
