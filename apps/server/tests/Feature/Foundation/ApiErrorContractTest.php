<?php

declare(strict_types=1);

use App\Core\Health\HealthReport;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Foundation\Models\DeviceSession;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Nyholm\Psr7\Factory\Psr17Factory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\FlowsFixtures;

// spec/05 section 1.4 (verifier round 2, N7): every refusal an /api/v1 caller can get is RFC 9457 problem+json with a
// stable `code` and a Bangla or English title, in production and on a developer PC alike. Before: a wrong app kind
// answered `{"message":"Invalid ability provided."}`, a permission not held `{"message":"This action is
// unauthorized."}`, and another user's device named the model class in production. The status codes stay as they
// were, and nothing in the body tells whether the thing asked for exists. Web pages keep their own answers.

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

dataset('n7 modes', [
    'production, debug off' => ['production', false],
    'developer PC, debug on' => ['local', true],
]);

/** Switches the running app to this mode. Call it AFTER the fixtures are made (the SMS log exists only in testing). */
function n7Mode(string $environment, bool $debug): void
{
    app()->detectEnvironment(fn (): string => $environment);
    config(['app.debug' => $debug]);
}

/** One API call on a fresh guard (as a new HTTP request would be), with the bearer token when given. */
function n7Call(string $method, string $uri, ?string $token = null, array $body = [], array $headers = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->json($method, $uri, $body, $headers + ($token === null ? [] : ['Authorization' => "Bearer {$token}"]));
}

/** @return array{0: string, 1: string} the Bangla and the English title of a code */
function n7Words(string $code): array
{
    $key = "auth_errors.{$code}";
    $bn = trans($key, [], 'bn');
    $en = trans($key, [], 'en');
    expect($bn)->toBeString()->not->toBe($key)->not->toBe('')
        ->and($en)->toBeString()->not->toBe($key)->not->toBe('')
        ->and($bn)->not->toBe($en);

    return [$bn, $en];
}

/** No class name, file, trace or framework message, whatever the mode. */
function n7AssertNothingInternal(TestResponse $answer): void
{
    $raw = (string) $answer->getContent();
    foreach (['App\\', 'Illuminate\\', 'Symfony\\', 'Laravel\\', 'exception', 'trace', 'file', '.php', 'vendor', 'SQLSTATE',
        'No query results', 'Invalid ability', 'unauthorized', 'could not be found', 'n7-secret'] as $needle) {
        expect(stripos($raw, $needle))->toBeFalse("the body holds `{$needle}`: {$raw}");
    }
}

/** The answer is a problem (spec/05 1.4) with this status and code and a translated title. @return array<string, mixed> the body */
function n7AssertProblem(TestResponse $answer, int $status, string $code, bool $placeholder = false): array
{
    $answer->assertStatus($status)->assertHeader('Content-Type', 'application/problem+json');
    $body = $answer->json();
    expect($body)->toBeArray()->toHaveKeys(['type', 'title', 'status', 'detail', 'instance', 'code'])
        ->and($body['code'])->toBe($code)
        ->and($body['status'])->toBe($status)
        ->and($body['type'])->toEndWith('/problems/'.str_replace('_', '-', $code))
        ->and($body)->not->toHaveKey('message')
        ->and($body)->not->toHaveKey('exception')
        ->and($body)->not->toHaveKey('trace');
    if (! $placeholder) {
        expect(n7Words($code))->toContain($body['title']);
    }

    return $body;
}

function n7MatchesOpenApi(string $path, string $method, TestResponse $response): void
{
    $validator = (new ValidatorBuilder)->fromYamlFile(base_path('openapi/openapi.yaml'))->getResponseValidator();
    $factory = new Psr17Factory;
    $psr = (new PsrHttpFactory($factory, $factory, $factory, $factory))->createResponse($response->baseResponse);

    $validator->validate(new OperationAddress($path, $method), $psr);
}

function n7Setting(string $key, mixed $value): void
{
    DB::table('setting_definitions')->where('key', $key)->update(['default_value' => json_encode($value)]);
    app(SettingsService::class)->forget([$key]);
}

/** @param  array<string, mixed>  $body */
function n7WithoutInstance(array $body): array
{
    unset($body['instance']);

    return $body;
}

// The three refusals the verifier named, on their real routes.

it('a patient token on a doctor-only route answers 403 forbidden as a problem (wrong app kind)', function (string $environment, bool $debug): void {
    [$token] = FlowsFixtures::appToken(FlowsFixtures::patient());
    n7Mode($environment, $debug);

    foreach (['/me/two-factor/recovery-codes', '/me/two-factor/confirm'] as $path) {
        $answer = n7Call('POST', "/api/v1{$path}", $token);

        n7AssertProblem($answer, 403, 'forbidden');
        n7AssertNothingInternal($answer);
        n7MatchesOpenApi($path, 'post', $answer);
    }
})->with('n7 modes');

it('a permission not held answers 403 forbidden as a problem, the same for a real and a made-up target', function (string $environment, bool $debug): void {
    [$token] = FlowsFixtures::appToken(FlowsFixtures::patient());
    $real = FlowsFixtures::login(['OPS']);
    n7Mode($environment, $debug);

    $forReal = n7Call('POST', "/api/v1/admin/users/{$real->id}/lock", $token, ['reason' => 'Abuse report']);
    $forNobody = n7Call('POST', '/api/v1/admin/users/'.Str::uuid7().'/lock', $token, ['reason' => 'Abuse report']);

    $body = n7AssertProblem($forReal, 403, 'forbidden');
    n7AssertNothingInternal($forReal);
    n7MatchesOpenApi('/admin/users/{id}/lock', 'post', $forReal);
    expect(n7WithoutInstance($forNobody->json()))->toBe(n7WithoutInstance($body))
        ->and($forNobody->getStatusCode())->toBe(403)
        ->and($real->refresh()->status)->toBe('active');
})->with('n7 modes');

it('another user\'s device answers 404 not_found as a problem, exactly like a device that never existed', function (string $environment, bool $debug): void {
    [$token, $ownDevice] = FlowsFixtures::appToken(FlowsFixtures::patient());
    $other = DeviceSession::factory()->create(['user_id' => FlowsFixtures::patient()->id]);
    n7Mode($environment, $debug);

    $forOther = n7Call('DELETE', "/api/v1/me/devices/{$other->getKey()}", $token);
    $forNobody = n7Call('DELETE', '/api/v1/me/devices/'.Str::uuid7(), $token);

    $body = n7AssertProblem($forOther, 404, 'not_found');
    n7AssertNothingInternal($forOther);
    n7MatchesOpenApi('/me/devices/{id}', 'delete', $forOther);
    expect((string) $forOther->getContent())->not->toContain('DeviceSession')
        ->and($body['title'])->not->toContain((string) $other->getKey())
        ->and($body['detail'])->not->toContain((string) $other->getKey())
        ->and(n7WithoutInstance($forNobody->json()))->toBe(n7WithoutInstance($body))
        ->and($forNobody->getStatusCode())->toBe(404)
        ->and($other->refresh()->revoked_at)->toBeNull()
        ->and(FlowsFixtures::tokens($ownDevice))->toBe(1);
})->with('n7 modes');

// The class of defect: every framework refusal on a real route.

it('no token and a wrong token answer 401 token_revoked as a problem', function (string $environment, bool $debug): void {
    n7Mode($environment, $debug);

    foreach ([null, 'garbage', '99999|'.str_repeat('a', 40)] as $token) {
        $answer = n7Call('GET', '/api/v1/me/devices', $token);

        n7AssertProblem($answer, 401, 'token_revoked');
        n7AssertNothingInternal($answer);
        n7MatchesOpenApi('/me/devices', 'get', $answer);
    }
})->with('n7 modes');

it('an unknown address under /api/v1 answers 404 not_found as a problem', function (string $environment, bool $debug): void {
    [$token] = FlowsFixtures::appToken(FlowsFixtures::patient());
    n7Mode($environment, $debug);

    foreach (['/api/v1/no-such-thing', '/api/v1/me/devices/not-a-uuid', '/api/v1/me/no-such-thing'] as $uri) {
        $answer = n7Call($uri === '/api/v1/me/devices/not-a-uuid' ? 'DELETE' : 'GET', $uri, $token);

        $body = n7AssertProblem($answer, 404, 'not_found');
        n7AssertNothingInternal($answer);
        expect($body['instance'])->toBe($uri);
    }
})->with('n7 modes');

it('a method the address does not take answers 405 method_not_allowed as a problem, with the Allow header', function (string $environment, bool $debug): void {
    n7Mode($environment, $debug);

    $answer = n7Call('DELETE', '/api/v1/auth/otp/request');

    n7AssertProblem($answer, 405, 'method_not_allowed');
    n7AssertNothingInternal($answer);
    expect((string) $answer->headers->get('Allow'))->toContain('POST');
})->with('n7 modes');

it('a refused input keeps its shape: 422 validation_failed with the field messages', function (string $environment, bool $debug): void {
    [, $ticket] = AccountsFlowsFixtures::signUpTicket();
    $register = AccountsFlowsFixtures::registerBody($ticket, ['birth_date' => $this->clock->now()->subYears(15)->format('Y-m-d')]);
    n7Mode($environment, $debug);

    // A Form Request of the API (ProblemValidation).
    $form = n7Call('POST', '/api/v1/auth/otp/request', null, ['phone' => '']);
    $body = n7AssertProblem($form, 422, 'validation_failed');
    n7AssertNothingInternal($form);
    n7MatchesOpenApi('/auth/otp/request', 'post', $form);
    expect($body['errors']['phone'] ?? null)->toBeArray()->not->toBe([])
        ->and($body['errors']['phone'][0])->toBeString()->not->toBe('');

    // A rule checked inside an Action (a plain ValidationException): the under-16 refusal of the sign-up.
    $action = n7Call('POST', '/api/v1/auth/register', null, $register);
    $body = n7AssertProblem($action, 422, 'validation_failed');
    n7AssertNothingInternal($action);
    n7MatchesOpenApi('/auth/register', 'post', $action);
    expect(array_keys($body['errors']))->toBe(['birth_date'])
        ->and($body['errors']['birth_date'][0])->toBeString()->not->toBe('')->not->toContain('{years}');
})->with('n7 modes');

it('a limit that is used up keeps its shape: 429 too_many_attempts with Retry-After', function (string $environment, bool $debug): void {
    config(['health.token' => 'n7-health-token-0123456789', 'health.rate_limit_per_minute' => 1]);
    app()->instance(HealthReport::class, new HealthReport([]));
    n7Setting('rate_limits.public', [1, 1]);
    n7Mode($environment, $debug);

    // A named limiter of spec/03 8.3 (RateLimits).
    n7Call('GET', '/api/v1/consent-texts/current')->assertOk();
    $named = n7Call('GET', '/api/v1/consent-texts/current');
    // The framework's own throttle exception (the health allowance; the first answer may be a report kept for 10 seconds).
    expect(n7Call('GET', '/api/v1/health', null, [], ['X-Health-Token' => 'n7-health-token-0123456789'])->getStatusCode())->toBeIn([200, 503]);
    $framework = n7Call('GET', '/api/v1/health', null, [], ['X-Health-Token' => 'n7-health-token-0123456789']);

    foreach ([$named, $framework] as $answer) {
        $body = n7AssertProblem($answer, 429, 'too_many_attempts', placeholder: true);
        n7AssertNothingInternal($answer);
        expect($body['retry_after_seconds'])->toBeInt()->toBeGreaterThan(0)
            ->and((int) $answer->headers->get('Retry-After'))->toBe($body['retry_after_seconds'])
            ->and($body['title'])->not->toContain('{m}')->not->toBe('Too Many Attempts.')
            ->and([
                str_replace('{m}', '1', (string) trans('auth_errors.too_many_attempts', [], 'bn')),
                str_replace('{m}', '1', (string) trans('auth_errors.too_many_attempts', [], 'en')),
            ])->toContain($body['title']);
    }
    n7MatchesOpenApi('/consent-texts/current', 'get', $named);
    n7MatchesOpenApi('/health', 'get', $framework);
})->with('n7 modes');

it('the health answer without access stays 404, now as a problem', function (): void {
    config(['health.token' => 'n7-health-token-0123456789']);
    n7Mode('production', false);

    foreach ([[], ['X-Health-Token' => 'wrong']] as $headers) {
        $answer = n7Call('GET', '/api/v1/health', null, [], $headers);

        n7AssertProblem($answer, 404, 'not_found');
        n7AssertNothingInternal($answer);
        n7MatchesOpenApi('/health', 'get', $answer);
    }
});

it('an unexpected error answers 500 server_error and shows no message, class or trace in production', function (): void {
    n7Mode('production', false);
    app()->bind(ConsentStatus::class, fn () => throw new RuntimeException('n7-secret at /var/www/server/app/Models/User.php for App\\Models\\User'));

    $answer = n7Call('GET', '/api/v1/consent-texts/current');

    $body = n7AssertProblem($answer, 500, 'server_error');
    n7AssertNothingInternal($answer);
    expect(array_keys($body))->toEqualCanonicalizing(['type', 'title', 'status', 'detail', 'instance', 'code']);
});

it('an unexpected error is still a problem with its code on a developer PC, with the cause for the developer and no trace', function (): void {
    n7Mode('local', true);
    app()->bind(ConsentStatus::class, fn () => throw new RuntimeException('n7-secret'));

    $answer = n7Call('GET', '/api/v1/consent-texts/current');

    $body = n7AssertProblem($answer, 500, 'server_error');
    expect(array_keys($body))->toEqualCanonicalizing(['type', 'title', 'status', 'detail', 'instance', 'code', 'debug'])
        ->and(array_keys($body['debug']))->toEqualCanonicalizing(['exception', 'message', 'file', 'line'])
        ->and($body['debug']['exception'])->toBe(RuntimeException::class)
        ->and($body['debug']['message'])->toBe('n7-secret')
        ->and($body['title'])->not->toContain('n7-secret')
        ->and($body['detail'])->not->toContain('n7-secret');
});

// The same rule for every other framework exception, on probe routes of the api group.

function n7Probes(): void
{
    Route::middleware('api')->prefix('api/v1/n7')->group(function (): void {
        Route::get('abort-401', fn () => abort(401, 'n7-secret'));
        Route::get('abort-403', fn () => abort(403, 'n7-secret'));
        Route::get('authorize', fn () => Gate::authorize('n7-no-such-ability'));
        Route::get('deny-as-404', fn () => throw (new AuthorizationException('n7-secret'))->withStatus(404));
        Route::get('model', fn () => throw (new ModelNotFoundException)->setModel(User::class, ['n7-secret']));
        Route::get('abort-404', fn () => abort(404, 'n7-secret'));
        Route::get('abort-409', fn () => abort(409, 'n7-secret'));
        Route::get('abort-418', fn () => abort(418, 'n7-secret'));
        Route::get('abort-422', fn () => abort(422, 'n7-secret'));
        Route::get('abort-400', fn () => abort(400, 'n7-secret'));
        Route::get('suspicious', fn () => throw new SuspiciousOperationException('n7-secret'));
        Route::get('too-large', fn () => throw new PostTooLargeException('n7-secret'));
        Route::get('abort-503', fn () => abort(503, 'n7-secret'));
        Route::get('abort-500', fn () => abort(500, 'n7-secret'));
        Route::get('abort-502', fn () => abort(502, 'n7-secret'));
        Route::get('type-error', fn () => strlen(...)([]));
        Route::get('query', fn () => DB::select('select * from n7_secret_table_that_is_not_there'));
        Route::post('validate', fn (Request $request) => $request->validate(['phone' => ['required'], 'pin' => ['required', 'digits:6']]));
        Route::get('throttled', fn () => 'ok')->middleware('throttle:1,1');
    });
}

it('every other framework exception under /api/v1 is a problem too, with no inner detail', function (string $environment, bool $debug, string $path, int $status, string $code): void {
    n7Probes();
    n7Mode($environment, $debug);

    $answer = n7Call('GET', "/api/v1/n7/{$path}");

    $body = n7AssertProblem($answer, $status, $code);
    expect($body['instance'])->toBe("/api/v1/n7/{$path}")
        ->and($body['title'])->not->toContain('n7-secret')
        ->and($body['detail'])->not->toContain('n7-secret');
    if ($status < 500 || ! $debug) {
        n7AssertNothingInternal($answer);
        expect($body)->not->toHaveKey('debug');
    }
})->with('n7 modes')->with([
    'abort(401)' => ['abort-401', 401, 'token_revoked'],
    'abort(403)' => ['abort-403', 403, 'forbidden'],
    'Gate::authorize' => ['authorize', 403, 'forbidden'],
    'a denial answered as 404' => ['deny-as-404', 404, 'not_found'],
    'a model not found' => ['model', 404, 'not_found'],
    'abort(404)' => ['abort-404', 404, 'not_found'],
    'abort(409): no own code' => ['abort-409', 409, 'request_refused'],
    'abort(418): no own code' => ['abort-418', 418, 'request_refused'],
    'abort(422): no field messages' => ['abort-422', 422, 'request_refused'],
    'abort(400)' => ['abort-400', 400, 'bad_request'],
    'a suspicious request' => ['suspicious', 400, 'bad_request'],
    'a body that is too large' => ['too-large', 413, 'payload_too_large'],
    'maintenance' => ['abort-503', 503, 'service_unavailable'],
    'abort(500)' => ['abort-500', 500, 'server_error'],
    'abort(502)' => ['abort-502', 502, 'server_error'],
    'a type error' => ['type-error', 500, 'server_error'],
    'a failed query' => ['query', 500, 'server_error'],
]);

it('a plain validate() call and a plain throttle under /api/v1 are problems of the usual shape', function (string $environment, bool $debug): void {
    n7Probes();
    n7Mode($environment, $debug);

    $invalid = n7Call('POST', '/api/v1/n7/validate', null, ['pin' => '12']);
    $body = n7AssertProblem($invalid, 422, 'validation_failed');
    n7AssertNothingInternal($invalid);
    expect(array_keys($body['errors']))->toEqualCanonicalizing(['phone', 'pin'])
        ->and((string) $invalid->getContent())->not->toContain('"12"');

    n7Call('GET', '/api/v1/n7/throttled')->assertOk();
    $limited = n7Call('GET', '/api/v1/n7/throttled');
    $body = n7AssertProblem($limited, 429, 'too_many_attempts', placeholder: true);
    n7AssertNothingInternal($limited);
    expect($body['retry_after_seconds'])->toBeInt()->toBeGreaterThan(0)
        ->and((int) $limited->headers->get('Retry-After'))->toBe($body['retry_after_seconds'])
        ->and($body['title'])->not->toContain('{m}');
})->with('n7 modes');

// Web pages keep their answers.

it('leaves the web alone: a web address is never answered with an API problem', function (): void {
    n7Mode('production', false);
    $this->withoutVite();

    $json = $this->getJson('/no-such-page-n7');
    $page = $this->get('/no-such-page-n7');
    $guest = $this->getJson('/app');

    $json->assertNotFound();
    $page->assertNotFound()->assertInertia(fn (Assert $error) => $error->component('website/error', false)->where('status', 404)->etc());
    $guest->assertUnauthorized();
    expect((string) $json->headers->get('Content-Type'))->not->toContain('problem+json')
        ->and($json->json('message'))->toBeString()
        ->and((string) $page->headers->get('Content-Type'))->not->toContain('json')
        ->and((string) $guest->headers->get('Content-Type'))->not->toContain('problem+json')
        ->and($guest->json('message'))->toBeString();
});
