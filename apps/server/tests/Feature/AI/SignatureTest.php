<?php

declare(strict_types=1);

use App\Core\Crypto\AiSignature;
use App\Modules\AI\Client\AiService;
use App\Modules\AI\Client\ServiceTrouble;
use App\Modules\AI\Enums\Trouble;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\AiServiceFake;
use Tests\Support\SettingsFixtures;

uses(RefreshDatabase::class);

/*
 * The signed talk with the AI service (plan-WP-20 decision 3, services/ai/openapi.yaml "Signature", T42).
 */

const AI_SIGN_ID = '0198c0de-0000-7000-8000-000000000001';

beforeEach(function (): void {
    $this->clock = SettingsFixtures::boot();
    $this->ai = AiServiceFake::boot();
});

function aiSignTrouble(Closure $call): ?Trouble
{
    try {
        $call();
    } catch (ServiceTrouble $e) {
        expect($e->getMessage())->toBe("ai service: {$e->trouble->value}")->and($e->getPrevious())->toBeNull();

        return $e->trouble;
    }

    return null;
}

/** @return array<string, mixed> */
function aiSignDone(string $id = AI_SIGN_ID, string $text = 'yes'): array
{
    return ['id' => $id, 'status' => 'done', 'error' => null, 'result' => ['text' => $text], 'usage' => test()->ai->usage];
}

it('signs as the service does: the example of both sides (services/ai/tests)', function (): void {
    $call = AiSignature::call('POST', '/v1/jobs', 1798500000, hash('sha256', '{"a":1}'));

    expect($call)->toBe('cabd6f4903a0d499a81e240e9f59ad9ffbbec5e2aa59d73b9aa514dcd624f322')
        ->and(AiSignature::answer($call, AI_SIGN_ID, 200, '1798500001', hash('sha256', '{}')))->toBe('053791a0d1a6a47d2f4ad996835d0ac36c7e57088ef265aff640327903a90533');
});

it('refuses to sign with a secret that is missing or short', function (string $which): void {
    foreach ([null, '', str_repeat('x', 31)] as $bad) {
        config(["core.ai.{$which}_secret" => $bad]);
        expect(fn () => $which === 'request' ? AiSignature::call('GET', '/', 1, '') : AiSignature::answer('', '', 200, '1', ''))
            ->toThrow(RuntimeException::class, 'AI_'.strtoupper($which).'_SECRET');
    }
})->with(['request', 'answer']);

it('names a case without leading back to it: always the same, sixteen letters, never the id', function (): void {
    $name = AiSignature::caseName(AI_SIGN_ID);

    expect($name)->toMatch('/^[0-9a-f]{16}$/')->toBe(AiSignature::caseName(AI_SIGN_ID))
        ->not->toBe(AiSignature::caseName('0198c0de-0000-7000-8000-000000000002'))
        ->and(str_contains(str_replace('-', '', AI_SIGN_ID), $name))->toBeFalse();
});

it('reads an answer that was signed for this very call', function (): void {
    $this->ai->instead[] = fn (Request $r): PromiseInterface => AiServiceFake::signed($r, AI_SIGN_ID, 200, aiSignDone());

    $said = app(AiService::class)->ask(AI_SIGN_ID);

    expect([$said->isRunning, $said->error, $said->result, $said->usage?->costUsdMicros])->toBe([false, null, ['text' => 'yes'], 1500]);
});

it('believes nothing that is not signed for this call, this task, this state and these words', function (Closure $answer): void {
    $this->ai->instead[] = $answer;

    expect(aiSignTrouble(fn () => app(AiService::class)->ask(AI_SIGN_ID)))->toBe(Trouble::NotBelieved);
})->with([
    'no signature' => [fn (Request $r): PromiseInterface => Http::response(aiSignDone())],
    'the secret of the other direction' => [fn (Request $r): PromiseInterface => AiServiceFake::signed($r, AI_SIGN_ID, 200, aiSignDone(), 'request-secret-for-the-tests-0123456789')],
    'signed for another task' => [fn (Request $r): PromiseInterface => AiServiceFake::signed($r, '0198c0de-0000-7000-8000-000000000002', 200, aiSignDone())],
    'signed for nobody' => [fn (Request $r): PromiseInterface => AiServiceFake::signed($r, '-', 200, aiSignDone())],
    'the words of another task' => [fn (Request $r): PromiseInterface => AiServiceFake::signed($r, AI_SIGN_ID, 200, aiSignDone('0198c0de-0000-7000-8000-000000000002'))],
    'another form' => [fn (Request $r): PromiseInterface => AiServiceFake::signed($r, AI_SIGN_ID, 200, ['id' => AI_SIGN_ID, 'status' => 'finished'])],
    'done without numbers' => [fn (Request $r): PromiseInterface => AiServiceFake::signed($r, AI_SIGN_ID, 200, ['usage' => null] + aiSignDone())],
    'a cost below zero' => [fn (Request $r): PromiseInterface => AiServiceFake::signed($r, AI_SIGN_ID, 200, ['usage' => ['cost_usd_micros' => -1] + test()->ai->usage] + aiSignDone())],
    'an error nobody agreed on' => [fn (Request $r): PromiseInterface => AiServiceFake::signed($r, AI_SIGN_ID, 200, ['status' => 'failed', 'error' => 'the patient said', 'result' => null] + aiSignDone())],
    'no JSON' => [fn (Request $r): PromiseInterface => AiServiceFake::signed($r, AI_SIGN_ID, 200, 'hello')],
    'sent on to another address' => [fn (Request $r): PromiseInterface => Http::response('', 302, ['Location' => 'http://elsewhere.test/'])],
]);

it('does not take an old answer, one with other words, or one with another state', function (): void {
    $old = null;
    $this->ai->instead[] = function (Request $r) use (&$old): PromiseInterface {
        $old = AiServiceFake::signed($r, AI_SIGN_ID, 200, aiSignDone());

        return $old;
    };
    app(AiService::class)->ask(AI_SIGN_ID);
    $this->clock->advance('1 second');
    $this->ai->instead[] = fn (): PromiseInterface => $old;
    $this->ai->instead[] = fn (Request $r): PromiseInterface => AiServiceFake::signed($r, AI_SIGN_ID, 200, aiSignDone())
        ->then(fn ($answer) => $answer->withBody(Utils::streamFor(json_encode(aiSignDone(text: 'no')))));
    $this->ai->instead[] = fn (Request $r): PromiseInterface => AiServiceFake::signed($r, AI_SIGN_ID, 202, aiSignDone())->then(fn ($answer) => $answer->withStatus(200));

    foreach (['old', 'other words', 'other state'] as $what) {
        expect(aiSignTrouble(fn () => app(AiService::class)->ask(AI_SIGN_ID)))->toBe(Trouble::NotBelieved, $what);
    }
});

it('names what is wrong by one word of ours', function (int $status, ?string $error, Trouble $trouble): void {
    $this->ai->instead[] = fn (Request $r): PromiseInterface => AiServiceFake::signed($r, AI_SIGN_ID, $status, $error === null ? null : ['error' => $error]);

    expect(aiSignTrouble(fn () => app(AiService::class)->give(AI_SIGN_ID, '{"id":"'.AI_SIGN_ID.'"}')))->toBe($trouble);
})->with([
    [404, 'unknown_job', Trouble::Unknown], [409, 'no_sound', Trouble::Unknown], [409, 'other_content', Trouble::OtherContent],
    [410, 'forgotten', Trouble::Forgotten], [413, 'too_big', Trouble::Refused], [422, 'bad_request', Trouble::Refused],
    [422, 'unknown_adapter', Trouble::Refused], [503, 'busy', Trouble::Busy], [500, null, Trouble::Away],
]);

it('takes a refusal of a task the service could not read, which is signed for nobody', function (): void {
    $this->ai->instead[] = fn (Request $r): PromiseInterface => AiServiceFake::signed($r, '-', 422, ['error' => 'bad_request']);

    expect(aiSignTrouble(fn () => app(AiService::class)->give(AI_SIGN_ID, '{"id":"'.AI_SIGN_ID.'"}')))->toBe(Trouble::Refused);
});

it('signs anew for 401 and 408, and calls an unsigned breakdown and silence "away"', function (): void {
    $this->ai->instead[] = fn (): PromiseInterface => Http::response(['error' => 'bad_signature'], 401);
    $this->ai->instead[] = fn (Request $r): PromiseInterface => AiServiceFake::signed($r, '-', 408, ['error' => 'too_slow']);
    $this->ai->instead[] = fn (): PromiseInterface => Http::response('Bad gateway', 502);
    $troubles = array_map(fn (): ?Trouble => aiSignTrouble(fn () => app(AiService::class)->ask(AI_SIGN_ID)), range(1, 3));
    $this->ai->silent = ['GET'];
    $troubles[] = aiSignTrouble(fn () => app(AiService::class)->ask(AI_SIGN_ID));

    expect($troubles)->toBe([Trouble::SignAgain, Trouble::SignAgain, Trouble::Away, Trouble::Away]);
});

it('gives each call the time of its own moment and nothing but bytes', function (): void {
    app(AiService::class)->bringSound(AI_SIGN_ID, "\x1aE\xdf\xa3sound");
    $this->clock->advance('90 seconds');
    app(AiService::class)->drop(AI_SIGN_ID);

    expect($this->ai->said())->toBe(['PUT /v1/sounds', 'DELETE /v1/jobs'])
        ->and($this->ai->calls[0]['body'])->toBe("\x1aE\xdf\xa3sound")
        ->and($this->ai->calls[1]['at'] - $this->ai->calls[0]['at'])->toBe(90)
        ->and($this->ai->deleted)->toBe([AI_SIGN_ID]);
});
