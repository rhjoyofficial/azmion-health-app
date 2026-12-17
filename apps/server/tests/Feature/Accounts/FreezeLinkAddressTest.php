<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Http\PublicUrl;
use App\Core\Notify\Models\MessageLog;
use App\Modules\Accounts\Actions\ConfirmPhoneChange;
use App\Modules\Accounts\Actions\StartPhoneChange;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\FlowsFixtures;

// Verifier round 2, N2 (plan-WP-07 decision 38, B-N2). The freeze link in the "this was not me" SMS is built from the
// configured public address (APP_URL) by App\Core\Http\PublicUrl, never from the request: whoever sends the confirm
// request chooses its Host header, and before the fix that host went into the SMS to the old number.

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    config(['app.url' => 'https://dorodi.example']);
});

/** The freeze SMS bodies sent to this (old) number. */
function n2FreezeSms(string $phone): array
{
    return MessageLog::query()->where('channel', 'sms')->where('template_key', 'security.phone_change_not_me')
        ->where('to_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone)))
        ->get()->map(fn (MessageLog $row): string => (string) $row->body_enc)->all();
}

it('the freeze link in the SMS uses the configured address whatever host the request names', function (array $headers): void {
    $user = FlowsFixtures::patient();
    $old = (string) $user->phone_enc;
    $new = FlowsFixtures::phone();
    [$token, $deviceId] = FlowsFixtures::appToken($user);
    $auth = ['Authorization' => "Bearer {$token}"];
    DB::table('device_sessions')->where('id', $deviceId)->update(['step_up_at' => $this->clock->now()]);
    app('auth')->forgetGuards();
    $started = $this->postJson('/api/v1/me/phone-change', ['phone' => $new], $auth + $headers)->assertCreated();

    app('auth')->forgetGuards();
    $this->postJson("/api/v1/me/phone-change/{$started->json('request_id')}/confirm", [
        'ticket' => $started->json('phone_change_ticket'),
        'old_code' => AccountsFlowsFixtures::codeFor($old), 'new_code' => AccountsFlowsFixtures::codeFor($new),
    ], $auth + $headers)->assertNoContent();

    $sms = n2FreezeSms($old);
    expect($sms)->toHaveCount(1)
        ->and($sms[0])->toContain('https://dorodi.example/freeze/')
        ->and($sms[0])->not->toContain('evil.example')
        ->and(preg_match_all('~https?://[^\s/]+~u', $sms[0], $hosts))->toBe(1)
        ->and($hosts[0])->toBe(['https://dorodi.example']);
})->with([
    'Host header' => [['Host' => 'evil.example']],
    'Host header with a port' => [['Host' => 'evil.example:8443']],
    'X-Forwarded-Host' => [['X-Forwarded-Host' => 'evil.example', 'X-Forwarded-Proto' => 'http']],
    'both' => [['Host' => 'evil.example', 'X-Forwarded-Host' => 'evil.example']],
]);

it('joins the configured address and the path with one slash, keeping a base path', function (string $base, string $path, string $expected): void {
    config(['app.url' => $base]);

    expect(PublicUrl::to($path))->toBe($expected);
})->with([
    ['https://dorodi.example', '/freeze/abc', 'https://dorodi.example/freeze/abc'],
    ['https://dorodi.example/', 'freeze/abc', 'https://dorodi.example/freeze/abc'],
    ['https://dorodi.example:8443', '/freeze/abc', 'https://dorodi.example:8443/freeze/abc'],
    ['https://dorodi.example/app/', '/freeze/abc', 'https://dorodi.example/app/freeze/abc'],
    ['http://localhost:8080', '/freeze/abc', 'http://localhost:8080/freeze/abc'],
]);

it('refuses a configured address that cannot go into a message', function (mixed $base, string $environment): void {
    config(['app.url' => $base]);
    app()->detectEnvironment(fn (): string => $environment);

    expect(fn () => PublicUrl::to('/freeze/abc'))->toThrow(RuntimeException::class);
})->with([
    'empty' => ['', 'testing'],
    'null' => [null, 'testing'],
    'no scheme' => ['dorodi.example', 'testing'],
    'not http' => ['ftp://dorodi.example', 'testing'],
    'javascript' => ['javascript://dorodi.example', 'testing'],
    'no host' => ['https://', 'testing'],
    'a user in it' => ['https://someone:secret@dorodi.example', 'testing'],
    'a query in it' => ['https://dorodi.example/?next=1', 'testing'],
    'a fragment in it' => ['https://dorodi.example/#x', 'testing'],
    'a space in it' => ['https://dorodi .example', 'testing'],
    'plain http in production' => ['http://dorodi.example', 'production'],
    'plain http on staging' => ['http://dorodi.example', 'staging'],
]);

it('allows plain http only on a developer PC and in tests', function (string $environment): void {
    config(['app.url' => 'http://localhost:8080']);
    app()->detectEnvironment(fn (): string => $environment);

    expect(PublicUrl::to('/freeze/abc'))->toBe('http://localhost:8080/freeze/abc');
})->with(['local', 'testing']);

it('a phone move with an unusable configured address changes nothing: no SMS with a wrong link, no half-done move', function (): void {
    $user = FlowsFixtures::patient();
    $old = (string) $user->phone_enc;
    $new = FlowsFixtures::phone();
    $started = app(StartPhoneChange::class)->handle($user, Surface::PatientApp, $new, 'bn');
    config(['app.url' => 'not an address']);

    expect(fn () => app(ConfirmPhoneChange::class)->handle($user, Surface::PatientApp, $started['ticket'], $started['requestId'],
        AccountsFlowsFixtures::codeFor($old), AccountsFlowsFixtures::codeFor($new), null))->toThrow(RuntimeException::class);

    expect($user->refresh()->phone_enc)->toBe($old)
        ->and(DB::table('phone_change_requests')->where('id', $started['requestId'])->value('status'))->toBe('pending')
        ->and(DB::table('auth_tickets')->where('user_id', $user->id)->where('kind', 'phone_change')->whereNull('consumed_at')->count())->toBe(1)
        ->and(DB::table('auth_tickets')->where('user_id', $user->id)->where('kind', 'freeze')->count())->toBe(0)
        // Refused before the codes are looked at: nothing is spent, so the move still works once the address is set.
        ->and(DB::table('otp_codes')->whereNotNull('consumed_at')->count())->toBe(0)
        ->and(n2FreezeSms($old))->toBe([]);

    config(['app.url' => 'https://dorodi.example']);
    app(ConfirmPhoneChange::class)->handle($user, Surface::PatientApp, $started['ticket'], $started['requestId'],
        AccountsFlowsFixtures::codeFor($old), AccountsFlowsFixtures::codeFor($new), null);
    expect($user->refresh()->phone_enc)->toBe($new)
        ->and(n2FreezeSms($old)[0] ?? '')->toContain('https://dorodi.example/freeze/');
});
