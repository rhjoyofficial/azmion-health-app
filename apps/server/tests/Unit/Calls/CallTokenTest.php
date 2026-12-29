<?php

declare(strict_types=1);

use App\Core\Time\Clock;
use App\Modules\Calls\Support\LiveKit\CallRights;
use App\Modules\Calls\Support\LiveKit\CallToken;
use App\Modules\Calls\Support\LiveKit\HookSignature;
use Carbon\CarbonImmutable;
use Tests\TestCase;

pest()->extend(TestCase::class);

/*
 * plan-WP-16 decisions 5 and 9: what a token allows, and which notice is believed.
 */

const CALL_TOKEN_SECRET = 'a-secret-of-thirty-two-letters-xx';

function call16_tokens(string $secret = CALL_TOKEN_SECRET, string $key = 'devkey'): CallToken
{
    return new CallToken(app(Clock::class), $key, $secret);
}

/** @return array<string, mixed> */
function call16_claims(string $token): array
{
    return json_decode((string) base64_decode(strtr(explode('.', $token)[1], '-_', '+/'), true), true);
}

/** A notice as LiveKit signs it. @param array<string, mixed> $claims */
function call16_notice(string $body, array $claims = [], string $secret = CALL_TOKEN_SECRET, string $alg = 'HS256'): string
{
    $part = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    $now = CarbonImmutable::now()->getTimestamp();
    $all = array_filter(['iss' => 'devkey', 'nbf' => $now, 'exp' => $now + 300, 'sha256' => base64_encode(hash('sha256', $body, true)), ...$claims], static fn (mixed $claim): bool => $claim !== null);
    $signed = $part((string) json_encode(['alg' => $alg, 'typ' => 'JWT'])).'.'.$part((string) json_encode($all));

    return $signed.'.'.$part(hash_hmac('sha256', $signed, $secret, true));
}

beforeEach(fn () => $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00.400', 'UTC')));

it('names every right of a place, and none that we did not give', function (): void {
    $claims = call16_claims(call16_tokens()->join('room-1', 'place-1', new CallRights(false, false, true), 10));
    $now = CarbonImmutable::parse('2027-01-10 10:00:00', 'UTC')->getTimestamp();

    expect($claims)->toBe(['iss' => 'devkey', 'nbf' => $now, 'iat' => $now, 'exp' => $now + 600, 'sub' => 'place-1', 'video' => [
        'room' => 'room-1', 'roomJoin' => true, 'canPublish' => false, 'canSubscribe' => false, 'canPublishSources' => ['camera', 'microphone'],
        'canPublishData' => false, 'canUpdateOwnMetadata' => false, 'canSubscribeMetrics' => false, 'hidden' => false, 'recorder' => false, 'agent' => false,
        'roomCreate' => false, 'roomList' => false, 'roomAdmin' => false, 'roomRecord' => false, 'ingressAdmin' => false,
    ]]);
});

it('signs for twenty minutes at most, whatever the setting says', function (int $asked, int $seconds): void {
    $claims = call16_claims(call16_tokens()->join('room-1', 'place-1', new CallRights(true, true, true), $asked));

    expect($claims['exp'] - $claims['nbf'])->toBe($seconds);
})->with(['the longest' => [20, 1200], 'an old row' => [60, 1200], 'shorter' => [2, 120], 'nonsense' => [0, 60]]);

it('lets a consult by sound send no picture', function (): void {
    $video = call16_claims(call16_tokens()->join('room-1', 'place-1', new CallRights(true, true, false), 10))['video'];

    expect($video['canPublishSources'])->toBe(['microphone'])->and($video['canPublish'])->toBeTrue()->and($video['canSubscribe'])->toBeTrue();
});

it('refuses to work without a key or a secret', function (): void {
    expect(fn () => call16_tokens(''))->toThrow(RuntimeException::class)->and(fn () => call16_tokens(key: ''))->toThrow(RuntimeException::class);
});

it('reads only what it signed, inside its time', function (): void {
    $token = call16_tokens()->server(['roomList' => true]);
    [$head, $claims, $signature] = explode('.', $token);

    expect(call16_tokens()->read($token))->toBeArray()
        ->and(call16_tokens('another-secret')->read($token))->toBeNull()
        ->and(call16_tokens(key: 'another')->read($token))->toBeNull()
        ->and(call16_tokens()->read("{$head}.{$claims}"))->toBeNull()
        ->and(call16_tokens()->read("{$head}.{$claims}."))->toBeNull()
        ->and(call16_tokens()->read(call16_notice('x', alg: 'none')))->toBeNull()
        ->and(call16_tokens()->read(call16_notice('x', ['exp' => null])))->toBeNull();
    $this->travel(61)->seconds();
    expect(call16_tokens()->read($token))->toBeNull();
});

it('believes a notice only with our signature, the hash of its own body, and while it is young', function (): void {
    $body = '{"event":"participant_joined"}';
    $signature = new HookSignature(call16_tokens(), app(Clock::class));
    $now = CarbonImmutable::now()->getTimestamp();

    expect($signature->holds(call16_notice($body), $body))->toBeTrue()
        ->and($signature->holds('Bearer '.call16_notice($body), $body))->toBeTrue()
        ->and($signature->holds(call16_notice($body), $body.' '))->toBeFalse()
        ->and($signature->holds(call16_notice($body, secret: 'another'), $body))->toBeFalse()
        ->and($signature->holds('', $body))->toBeFalse()
        ->and($signature->holds(call16_notice($body, ['sha256' => null]), $body))->toBeFalse()
        ->and($signature->holds(call16_notice($body, ['sha256' => '']), $body))->toBeFalse()
        ->and($signature->holds(call16_notice($body, ['nbf' => null]), $body))->toBeFalse()
        ->and($signature->holds(call16_notice($body, ['nbf' => $now - 301, 'exp' => $now + 60]), $body))->toBeFalse()
        ->and($signature->holds(call16_notice($body, ['nbf' => $now - 299]), $body))->toBeTrue();
});

it('does not take the own token of a patient for a notice', function (): void {
    $token = call16_tokens()->join('room-1', 'place-1', new CallRights(true, true, true), 10);

    expect((new HookSignature(call16_tokens(), app(Clock::class)))->holds($token, ''))->toBeFalse();
});
