<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Core\Time\TestClock;
use App\Models\User;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/*
 * WP-18a: the kept answer of a vault request holds the title and the signed link of a health paper. It lies in the
 * table for a day and in every backup after that, so it is kept encrypted.
 */

const IDEM_SECRET_KEY = '0193b3a0-7c4e-7a1b-9c3d-0000000000e7';

// Key order, spaces, escapes and 1.0 as jsonb would NOT give them back.
const IDEM_SECRET_BODY = '{"title": "রক্ত পরীক্ষা HIV",  "b":1.0,"a":"\u0986","url":"https://files.test/vault/p1?signature=abc123","link":"https:\/\/files.test\/x","a2":{}}';

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    $this->seed(SettingDefinitionSeeder::class);

    $calls = $this->calls = new stdClass;
    $calls->count = 0;
    Route::post('/_test/idem-secret', function () use ($calls) {
        $calls->count++;

        return new Response(IDEM_SECRET_BODY, 201, ['Content-Type' => 'application/json']);
    })->middleware(['auth', Idempotency::class]);

    $this->actingAs(User::factory()->create());
});

function idemSecretPost(): TestResponse
{
    return test()->postJson('/_test/idem-secret', ['x' => 1], ['Idempotency-Key' => IDEM_SECRET_KEY]);
}

function idemKeptText(): string
{
    return (string) DB::scalar('SELECT response_body::text FROM idempotency_keys');
}

/** Puts another value where the answer is kept, as an older release or another key would have left it. */
function idemKeep(string $json): void
{
    DB::update('UPDATE idempotency_keys SET response_body = CAST(? AS jsonb)', [$json]);
}

it('keeps the answer encrypted: neither the title nor a link can be read in the table', function (): void {
    idemSecretPost()->assertStatus(201);

    $row = (string) DB::scalar('SELECT k::text FROM idempotency_keys k');
    expect(idemKeptText())->not->toBe('')
        ->and($row)->not->toContain('রক্ত')
        ->and($row)->not->toContain('HIV')
        ->and($row)->not->toContain('title')
        ->and($row)->not->toContain('files.test')
        ->and($row)->not->toContain('signature')
        ->and(Crypt::decryptString((string) json_decode(idemKeptText())))->toBe(IDEM_SECRET_BODY);
});

it('replays the first answer byte for byte', function (): void {
    $first = idemSecretPost();
    $again = idemSecretPost();

    $again->assertStatus(201)
        ->assertHeader(Idempotency::REPLAYED_HEADER, 'true')
        ->assertHeader('Content-Type', 'application/json');
    expect($first->getContent())->toBe(IDEM_SECRET_BODY)
        ->and($again->getContent())->toBe(IDEM_SECRET_BODY)
        ->and($this->calls->count)->toBe(1);
});

it('still replays a row that was kept in clear before', function (string $plain): void {
    idemSecretPost()->assertStatus(201);
    idemKeep($plain);

    $again = idemSecretPost();

    $again->assertStatus(201)->assertHeader(Idempotency::REPLAYED_HEADER, 'true');
    expect($again->getContent())->toBe($plain)
        ->and($this->calls->count)->toBe(1);
})->with(['an object' => '{"run": 1}', 'a list' => '[1, 2]']);

it('answers the status without a body when the kept answer cannot be decrypted, and does not run again', function (Closure $kept): void {
    idemSecretPost()->assertStatus(201);
    idemKeep((string) json_encode($kept()));

    $again = idemSecretPost();

    $again->assertStatus(201)->assertHeader(Idempotency::REPLAYED_HEADER, 'true');
    expect($again->getContent())->toBe('')
        ->and($this->calls->count)->toBe(1);
})->with([
    'written with another key' => [fn (): string => (new Encrypter(random_bytes(32), 'aes-256-cbc'))->encryptString(IDEM_SECRET_BODY)],
    'damaged' => [fn (): string => substr(Crypt::encryptString(IDEM_SECRET_BODY), 0, -12)],
    'not a ciphertext' => [fn (): string => 'plain words'],
]);
