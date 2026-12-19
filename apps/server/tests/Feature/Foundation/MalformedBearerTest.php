<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\FlowsFixtures;

// plan-WP-07 decision 28, spec/05 1.4 (verifier round 2, N4): a bearer token whose id part is not a plain positive
// whole number that fits a bigint is refused before any query. The answer is the one every wrong token gets, 401
// problem+json `token_revoked`, and no error is logged. Before: PostgreSQL refused the bigint cast (22P02, 22003),
// the caller got HTTP 500 and anyone could fill the error log without signing in.

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

/**
 * One API call with this exact Authorization header value, on a fresh guard (as a new HTTP request would be), with
 * the default log channel captured to a real file (the `single` driver with its taps, as LogScanTest does) and every
 * query on the token table recorded.
 *
 * @return array{0: TestResponse, 1: string, 2: list<string>} the answer, the log text, the queries on the token table
 */
function n4Call(string $method, string $uri, string $authorization): array
{
    $path = storage_path('logs/n4-'.Str::uuid()->toString().'.log');
    config([
        'logging.channels.n4' => array_merge(config('logging.channels.single'), ['path' => $path]),
        'logging.default' => 'n4',
    ]);
    Log::forgetChannel('n4');
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        if (str_contains($query->sql, 'personal_access_tokens')) {
            $queries[] = $query->sql;
        }
    });
    app('auth')->forgetGuards();

    try {
        $answer = test()->json($method, $uri, [], ['Authorization' => $authorization]);
        $text = is_file($path) ? (string) file_get_contents($path) : '';
    } finally {
        Log::forgetChannel('n4');
        if (is_file($path)) {
            unlink($path);
        }
    }

    return [$answer, $text, $queries];
}

function n4AssertNoErrorLogged(string $log): void
{
    expect(preg_match('/\.(ERROR|CRITICAL|ALERT|EMERGENCY)\b/', $log))->toBe(0, "an error was logged:\n".Str::limit($log, 600))
        ->and($log)->not->toContain('SQLSTATE');
}

/** Token texts whose id part can never be a row id. The secret part is never looked at. */
dataset('n4 malformed tokens', [
    'letters as the id (verifier)' => ['x|y'],
    'a decimal id (verifier)' => ['1.5|abc'],
    'a 24 digit id (verifier)' => ['999999999999999999999999|abc'],
    'an empty id' => ['|abc'],
    'a bare bar' => ['|'],
    'a negative id' => ['-1|abc'],
    'a leading plus' => ['+1|abc'],
    'a space before the id' => [' 12|abc'],
    'a space after the id' => ['12 |abc'],
    'a tab inside the id' => ["1\t2|abc"],
    'zero' => ['0|abc'],
    'a leading zero' => ['012|abc'],
    'one above the bigint maximum (19 digits)' => ['9223372036854775808|abc'],
    'the largest 19 digit number' => ['9999999999999999999|abc'],
    'a 20 digit id' => ['99999999999999999999|abc'],
    'an exponent' => ['1e3|abc'],
    'a hex id' => ['0x1A|abc'],
    'Bangla digits' => ['১২|abc'],
    'an id with a null byte' => ["12\0|abc"],
    'an empty secret' => ['12|'],
    'a uuid as the id' => ['01a27e95-c4a1-7570-aa3a-d5c56cd7cedf|abc'],
    'SQL in the id' => ['1 OR 1=1|abc'],
]);

it('answers 401 token_revoked to a malformed bearer token, asks the token table nothing and logs no error', function (string $token, string $method, string $uri): void {
    [$answer, $log, $queries] = n4Call($method, $uri, "Bearer {$token}");

    $answer->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'token_revoked')
        ->assertJsonPath('status', 401);
    expect($queries)->toBe([]);
    n4AssertNoErrorLogged($log);
})->with('n4 malformed tokens')->with([
    'GET /me/devices (auth, token-fresh, ability, permission)' => ['GET', '/api/v1/me/devices'],
    'POST /auth/logout (auth only)' => ['POST', '/api/v1/auth/logout'],
]);

it('gives a malformed token the same answer as a well-formed token that does not exist', function (): void {
    [$wrong] = n4Call('GET', '/api/v1/me/devices', 'Bearer 12|'.str_repeat('a', 40));
    [$malformed] = n4Call('GET', '/api/v1/me/devices', 'Bearer x|y');

    $wrong->assertUnauthorized()->assertJsonPath('code', 'token_revoked');
    expect($malformed->getStatusCode())->toBe($wrong->getStatusCode())
        ->and($malformed->json())->toBe($wrong->json())
        ->and($malformed->headers->get('Content-Type'))->toBe($wrong->headers->get('Content-Type'));
});

it('still looks up an id that fits a bigint, up to its maximum, and answers 401 without an error', function (string $id): void {
    [$answer, $log, $queries] = n4Call('GET', '/api/v1/me/devices', "Bearer {$id}|".str_repeat('a', 40));

    $answer->assertUnauthorized()->assertHeader('Content-Type', 'application/problem+json')->assertJsonPath('code', 'token_revoked');
    expect($queries)->not->toBe([]);
    n4AssertNoErrorLogged($log);
})->with(['1', '99999', '9223372036854775807']);

it('a real token still signs in; the same token with a padded or spaced id does not', function (): void {
    [$token] = FlowsFixtures::appToken(FlowsFixtures::patient());
    [$id, $secret] = explode('|', $token, 2);

    [$real, $log] = n4Call('GET', '/api/v1/me/devices', "Bearer {$token}");
    $real->assertOk();
    n4AssertNoErrorLogged($log);

    foreach (["0{$id}|{$secret}", "+{$id}|{$secret}", " {$id}|{$secret}", "{$id}.0|{$secret}"] as $alias) {
        [$answer, $log, $queries] = n4Call('GET', '/api/v1/me/devices', "Bearer {$alias}");
        $answer->assertUnauthorized()->assertJsonPath('code', 'token_revoked');
        expect($queries)->toBe([]);
        n4AssertNoErrorLogged($log);
    }
});

it('a token without a bar is looked up by its hash only, never as an id', function (string $token): void {
    [$answer, $log] = n4Call('GET', '/api/v1/me/devices', "Bearer {$token}");

    $answer->assertUnauthorized()->assertHeader('Content-Type', 'application/problem+json')->assertJsonPath('code', 'token_revoked');
    n4AssertNoErrorLogged($log);
})->with(['garbage', '999999999999999999999999', '1.5', str_repeat('9', 5000)]);
