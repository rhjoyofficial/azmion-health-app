<?php

declare(strict_types=1);

use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Nyholm\Psr7\Factory\Psr17Factory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\FlowsFixtures;

// FR-FND-13 for the WP-07 group C API: the real answers of the sign-in, account and security routes match
// openapi/openapi.yaml (paths, status codes, bodies, problem+json).

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

function signInOpenApiMatches(string $path, string $method, TestResponse $response): void
{
    $validator = (new ValidatorBuilder)->fromYamlFile(base_path('openapi/openapi.yaml'))->getResponseValidator();
    $factory = new Psr17Factory;
    $psr = (new PsrHttpFactory($factory, $factory, $factory, $factory))->createResponse($response->baseResponse);

    $validator->validate(new OperationAddress($path, $method), $psr);
    expect(true)->toBeTrue();
}

it('the patient app sign-in answers match the contract, step by step and as problems', function (): void {
    $user = FlowsFixtures::patient();
    $phone = (string) $user->phone_enc;

    signInOpenApiMatches('/auth/otp/request', 'post', $this->postJson('/api/v1/auth/otp/request', ['phone' => $phone])->assertStatus(202));
    signInOpenApiMatches('/auth/otp/request', 'post', $this->postJson('/api/v1/auth/otp/request', ['phone' => '123'])->assertStatus(422));
    signInOpenApiMatches('/auth/otp/verify', 'post', $this->postJson('/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => '000000'])->assertStatus(422));
    $this->postJson('/api/v1/auth/otp/request', ['phone' => $phone]);
    $step = $this->postJson('/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => FlowsFixtures::code($phone)])->assertOk();
    signInOpenApiMatches('/auth/otp/verify', 'post', $step);
    signInOpenApiMatches('/auth/pin/verify', 'post', $this->postJson('/api/v1/auth/pin/verify', ['ticket' => $step->json('ticket'), 'pin' => '000999'])->assertStatus(422));
    $signedIn = $this->postJson('/api/v1/auth/pin/verify', ['ticket' => $step->json('ticket'), 'pin' => FlowsFixtures::PIN])->assertOk();
    signInOpenApiMatches('/auth/pin/verify', 'post', $signedIn);

    app('auth')->forgetGuards();
    signInOpenApiMatches('/auth/logout', 'post', $this->postJson('/api/v1/auth/logout', [], ['Authorization' => 'Bearer '.$signedIn->json('token')])->assertNoContent());
});

it('the doctor app challenge, register, consent texts and the me routes match the contract', function (): void {
    $doctor = FlowsFixtures::login(['DOC']);
    $answer = FlowsFixtures::apiSignIn($doctor, 'doctor', pin: null);
    signInOpenApiMatches('/auth/two-factor/challenge', 'post',
        $this->postJson('/api/v1/auth/two-factor/challenge', ['ticket' => $answer->json('ticket'), 'pin' => FlowsFixtures::PIN])->assertOk());

    [, $ticket] = AccountsFlowsFixtures::signUpTicket();
    signInOpenApiMatches('/auth/register', 'post', $this->postJson('/api/v1/auth/register', AccountsFlowsFixtures::registerBody($ticket))->assertCreated());
    signInOpenApiMatches('/consent-texts/current', 'get', $this->getJson('/api/v1/consent-texts/current')->assertOk());

    $patient = FlowsFixtures::patient();
    [$token, $deviceId] = FlowsFixtures::appToken($patient, Surface::PatientApp);
    $auth = ['Authorization' => "Bearer {$token}"];
    app('auth')->forgetGuards();
    signInOpenApiMatches('/me/two-factor', 'get', $this->getJson('/api/v1/me/two-factor', $auth)->assertOk());
    app('auth')->forgetGuards();
    signInOpenApiMatches('/me/devices', 'get', $this->getJson('/api/v1/me/devices', $auth)->assertOk());
    app('auth')->forgetGuards();
    signInOpenApiMatches('/me/step-up', 'post', $this->postJson('/api/v1/me/step-up', ['pin' => FlowsFixtures::PIN], $auth)->assertNoContent());
    app('auth')->forgetGuards();
    signInOpenApiMatches('/me/two-factor/disable', 'post', $this->postJson('/api/v1/me/two-factor/disable', ['pin' => FlowsFixtures::PIN], $auth)->assertNoContent());
    app('auth')->forgetGuards();
    signInOpenApiMatches('/me/pin', 'put', $this->putJson('/api/v1/me/pin', ['current_pin' => FlowsFixtures::PIN, 'pin' => '927361', 'pin_confirmation' => '927361'], $auth)->assertNoContent());
    DB::table('device_sessions')->where('id', $deviceId)->update(['step_up_at' => $this->clock->now()]);
    app('auth')->forgetGuards();
    signInOpenApiMatches('/me/phone-change', 'post', $this->postJson('/api/v1/me/phone-change', ['phone' => FlowsFixtures::phone()], $auth)->assertCreated());
    app('auth')->forgetGuards();
    signInOpenApiMatches('/me/two-factor', 'get', $this->getJson('/api/v1/me/two-factor', ['Authorization' => 'Bearer nope'])->assertUnauthorized());
});
