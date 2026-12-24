<?php

declare(strict_types=1);

use App\Core\Http\Idempotency\ClaimOutcome;
use App\Core\Http\Idempotency\IdempotencyKeys;
use App\Core\Http\Middleware\Idempotency;
use App\Core\Http\Models\IdempotencyKey;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\FactorsFixtures;

const IDEM_KEY = '0193b3a0-7c4e-7a1b-9c3d-0000000000e1';

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    $this->seed(SettingDefinitionSeeder::class);

    // Every handler run is counted: a replay must not run the handler again.
    $calls = $this->calls = new stdClass;
    $calls->count = 0;

    Route::middleware(['auth', Idempotency::class])->group(function () use ($calls): void {
        Route::post('/_test/idem/{thing}', function (Request $request, string $thing) use ($calls) {
            $calls->count++;

            return response()->json(['thing' => $thing, 'run' => $calls->count, 'received' => $request->all()], 201);
        });
        Route::post('/_test/idem-fail/{how}', function (string $how) use ($calls) {
            $calls->count++;

            return match ($how) {
                'server-error' => response()->json(['message' => 'down'], 500),
                'refused' => response()->json(['message' => 'no'], 422),
                default => throw new RuntimeException('handler crashed'),
            };
        });
        Route::get('/_test/idem-read', fn () => response()->json(['ok' => true]));
    });
    Route::post('/_test/idem-no-auth', fn () => response()->json(['ok' => true]))->middleware(Idempotency::class);

    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    // WP-07 group B: set() now checks the edit permission and the step-up itself; these tests are about other things.
    FactorsFixtures::allowSettings();
});

function idemPost(string $uri, array $body, ?string $key = IDEM_KEY): TestResponse
{
    return test()->postJson($uri, $body, $key === null ? [] : ['Idempotency-Key' => $key]);
}

it('replays the first answer for the same key and body, and runs the handler once', function (): void {
    $first = idemPost('/_test/idem/a', ['amount_taka' => 500, 'note' => 'first']);
    $second = idemPost('/_test/idem/a', ['amount_taka' => 500, 'note' => 'first']);

    $first->assertStatus(201)->assertHeaderMissing(Idempotency::REPLAYED_HEADER);
    $second->assertStatus(201)
        ->assertHeader(Idempotency::REPLAYED_HEADER, 'true')
        ->assertHeader('Content-Type', 'application/json');
    expect($second->json())->toEqual($first->json())
        ->and($second->json('run'))->toBe(1)
        ->and($this->calls->count)->toBe(1);

    $row = IdempotencyKey::query()->sole();
    expect($row->user_id)->toBe($this->user->id)
        ->and($row->route)->toBe('POST /_test/idem/a')
        ->and($row->response_status)->toBe(201)
        ->and($row->locked_until)->toBeNull()
        ->and($row->expires_at->toIso8601ZuluString())->toBe('2027-01-16T06:00:00Z');
});

it('treats a retry with its JSON keys in another order as the same request', function (): void {
    idemPost('/_test/idem/a', ['a' => 1, 'nested' => ['x' => 1, 'y' => [3, 2]]])->assertStatus(201);
    idemPost('/_test/idem/a', ['nested' => ['y' => [3, 2], 'x' => 1], 'a' => 1])
        ->assertStatus(201)
        ->assertHeader(Idempotency::REPLAYED_HEADER, 'true');

    expect($this->calls->count)->toBe(1);
});

it('refuses the same key with a different body with 409 idempotency_key_reused', function (): void {
    idemPost('/_test/idem/a', ['amount_taka' => 500])->assertStatus(201);
    $reused = idemPost('/_test/idem/a', ['amount_taka' => 501]);

    $reused->assertStatus(409)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJson(['status' => 409, 'code' => 'idempotency_key_reused', 'instance' => '/_test/idem/a']);
    expect($this->calls->count)->toBe(1);
});

it('refuses the same key on another path or with another list order', function (): void {
    idemPost('/_test/idem/a', ['ids' => [1, 2]])->assertStatus(201);

    idemPost('/_test/idem/b', ['ids' => [1, 2]])->assertStatus(409)->assertJson(['code' => 'idempotency_key_reused']);
    idemPost('/_test/idem/a', ['ids' => [2, 1]])->assertStatus(409)->assertJson(['code' => 'idempotency_key_reused']);
    expect($this->calls->count)->toBe(1);
});

it('answers 400 problem details when the key is missing or not a UUID, and runs nothing', function (): void {
    idemPost('/_test/idem/a', ['x' => 1], key: null)
        ->assertStatus(400)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJson(['code' => 'idempotency_key_required']);
    idemPost('/_test/idem/a', ['x' => 1], key: 'not-a-uuid')
        ->assertStatus(400)
        ->assertJson(['code' => 'idempotency_key_invalid']);

    expect($this->calls->count)->toBe(0)
        ->and(IdempotencyKey::query()->count())->toBe(0);
});

it('answers 409 idempotency_request_in_progress while the first request still holds the key', function (): void {
    insertIdemRow($this->user->id, lockedUntil: '2027-01-15 06:01:00+00');

    idemPost('/_test/idem/a', ['x' => 1])
        ->assertStatus(409)
        ->assertJson(['code' => 'idempotency_request_in_progress']);
    expect($this->calls->count)->toBe(0);
});

it('lets a retry take over a key whose first run died without an answer', function (): void {
    insertIdemRow($this->user->id, lockedUntil: '2027-01-15 05:59:00+00');

    idemPost('/_test/idem/a', ['x' => 1])->assertStatus(201)->assertHeaderMissing(Idempotency::REPLAYED_HEADER);

    expect($this->calls->count)->toBe(1)
        ->and(IdempotencyKey::query()->sole()->response_status)->toBe(201);
});

it('keeps the key for api.idempotency_hours (default 24) on the Clock, then lets it be used again', function (): void {
    idemPost('/_test/idem/a', ['x' => 1])->assertStatus(201);

    $this->clock->advance('23 hours 59 minutes');
    idemPost('/_test/idem/a', ['x' => 2])->assertStatus(409);

    $this->clock->advance('1 minute');
    $again = idemPost('/_test/idem/a', ['x' => 2]);

    $again->assertStatus(201)->assertHeaderMissing(Idempotency::REPLAYED_HEADER)->assertJson(['run' => 2]);
    expect(IdempotencyKey::query()->sole()->expires_at->toIso8601ZuluString())->toBe('2027-01-17T06:00:00Z');
});

it('reads the window from the setting, not from config', function (): void {
    app(SettingsService::class)->set('api.idempotency_hours', 2, SettingScope::global(), 'Shorter window for the test');

    idemPost('/_test/idem/a', ['x' => 1])->assertStatus(201);
    $this->clock->advance('2 hours');

    idemPost('/_test/idem/a', ['x' => 1])->assertStatus(201)->assertJson(['run' => 2]);
});

it('does not keep a 5xx, an exception or a 4xx: the key is released and a retry runs again', function (string $how): void {
    $failed = idemPost("/_test/idem-fail/{$how}", []);

    expect($failed->status())->toBeGreaterThanOrEqual(400)
        ->and(IdempotencyKey::query()->count())->toBe(0);

    idemPost("/_test/idem-fail/{$how}", [])->assertHeaderMissing(Idempotency::REPLAYED_HEADER);
    expect($this->calls->count)->toBe(2);
})->with(['server-error', 'exception', 'refused']);

it('lets a released key serve another request', function (): void {
    idemPost('/_test/idem-fail/refused', [])->assertStatus(422);

    idemPost('/_test/idem-fail/server-error', ['fixed' => true])->assertStatus(500);
    expect($this->calls->count)->toBe(2);
});

it('scopes keys per user', function (): void {
    $other = User::factory()->create();

    idemPost('/_test/idem/a', ['x' => 1])->assertStatus(201)->assertJson(['run' => 1]);
    $this->actingAs($other);
    idemPost('/_test/idem/a', ['x' => 1])->assertStatus(201)->assertHeaderMissing(Idempotency::REPLAYED_HEADER)->assertJson(['run' => 2]);

    expect(IdempotencyKey::query()->pluck('user_id')->sort()->values()->all())
        ->toBe(collect([$this->user->id, $other->id])->sort()->values()->all());
});

it('passes safe methods through without a key', function (): void {
    $this->getJson('/_test/idem-read')->assertOk();

    expect(IdempotencyKey::query()->count())->toBe(0);
});

it('answers 401 when no user is signed in', function (): void {
    auth()->logout();

    idemPost('/_test/idem-no-auth', [])->assertStatus(401);
    expect(IdempotencyKey::query()->count())->toBe(0);
});

it('replays under a clock with microseconds: the claim is completed, the handler runs once', function (): void {
    // The real clock always has microseconds; the claim must still match its own row when it completes.
    $this->clock->set('2027-01-15 06:00:00.123456');

    idemPost('/_test/idem/a', ['x' => 1])->assertStatus(201);
    $this->clock->advance('1 second');
    $again = idemPost('/_test/idem/a', ['x' => 1]);

    $again->assertStatus(201)->assertHeader(Idempotency::REPLAYED_HEADER, 'true')->assertJson(['run' => 1]);
    expect($this->calls->count)->toBe(1)
        ->and(IdempotencyKey::query()->sole()->locked_until)->toBeNull();
});

it('releases the key under a clock with microseconds, so the retry runs', function (): void {
    $this->clock->set('2027-01-15 06:00:00.123456');

    idemPost('/_test/idem-fail/refused', [])->assertStatus(422);

    expect(IdempotencyKey::query()->count())->toBe(0);
    idemPost('/_test/idem-fail/refused', [])->assertStatus(422)->assertHeaderMissing(Idempotency::REPLAYED_HEADER);
    expect($this->calls->count)->toBe(2);
});

it('lets only the current owner complete or release a claim, by its lock token', function (): void {
    $keys = app(IdempotencyKeys::class);
    $this->clock->set('2027-01-15 06:00:00.123456');
    $first = $keys->claim($this->user->id, IDEM_KEY, 'POST /x', str_repeat('ab', 32), 24, 120);

    // The first run hangs past its lock; a retry takes over.
    $this->clock->advance('121 seconds');
    $second = $keys->claim($this->user->id, IDEM_KEY, 'POST /x', str_repeat('ab', 32), 24, 120);
    expect($first->outcome)->toBe(ClaimOutcome::Run)
        ->and($second->outcome)->toBe(ClaimOutcome::Run)
        ->and($second->lockToken)->not->toBe($first->lockToken);

    $keys->release($first);
    expect($keys->complete($first, 201, '{"run":1}'))->toBeFalse()
        ->and(IdempotencyKey::query()->sole()->lock_token)->toBe($second->lockToken)
        ->and($keys->complete($second, 201, '{"run":2}'))->toBeTrue();

    $row = IdempotencyKey::query()->sole();
    expect(Crypt::decryptString($row->response_body))->toBe('{"run":2}')
        ->and($row->lock_token)->toBeNull()
        ->and($row->locked_until)->toBeNull();
});

it('leaves no write behind when the handler throws inside its transaction, and the retry runs once', function (): void {
    // The contract for IDEM routes (Idempotency class comment): every write in ONE transaction that commits only
    // on success. A crash then leaves nothing, the key is released, and the retry does the work exactly once.
    DB::statement('CREATE TEMPORARY TABLE idem_tx_probe (run integer NOT NULL)');
    $calls = $this->calls;
    Route::post('/_test/idem-tx', function () use ($calls) {
        $calls->count++;
        DB::transaction(function () use ($calls): void {
            DB::insert('INSERT INTO idem_tx_probe (run) VALUES (?)', [$calls->count]);
            if ($calls->count === 1) {
                throw new RuntimeException('crash after the write');
            }
        });

        return response()->json(['run' => $calls->count], 201);
    })->middleware(['auth', Idempotency::class]);

    idemPost('/_test/idem-tx', ['x' => 1])->assertStatus(500);
    expect(DB::scalar('SELECT count(*) FROM idem_tx_probe'))->toBe(0)
        ->and(IdempotencyKey::query()->count())->toBe(0);

    idemPost('/_test/idem-tx', ['x' => 1])->assertStatus(201)->assertJson(['run' => 2]);
    idemPost('/_test/idem-tx', ['x' => 1])->assertStatus(201)->assertHeader(Idempotency::REPLAYED_HEADER, 'true');

    expect(DB::select('SELECT run FROM idem_tx_probe'))->toHaveCount(1)
        ->and(DB::scalar('SELECT run FROM idem_tx_probe'))->toBe(2)
        ->and($this->calls->count)->toBe(2);
});

it('prunes only expired keys that are not running', function (): void {
    $other = User::factory()->create();
    insertIdemRow($this->user->id, key: '0193b3a0-7c4e-7a1b-9c3d-0000000000f1', expiresAt: '2027-01-15 05:00:00+00', status: 201);
    insertIdemRow($this->user->id, key: '0193b3a0-7c4e-7a1b-9c3d-0000000000f2', expiresAt: '2027-01-15 06:00:00+00', status: 201);
    insertIdemRow($other->id, key: '0193b3a0-7c4e-7a1b-9c3d-0000000000f3', expiresAt: '2027-01-15 07:00:00+00', status: 201);
    insertIdemRow($other->id, key: '0193b3a0-7c4e-7a1b-9c3d-0000000000f4', expiresAt: '2027-01-15 05:00:00+00', lockedUntil: '2027-01-15 06:01:00+00');

    $this->artisan('model:prune', ['--model' => [IdempotencyKey::class]])->assertSuccessful();

    expect(IdempotencyKey::query()->orderBy('key')->pluck('key')->all())
        ->toBe(['0193b3a0-7c4e-7a1b-9c3d-0000000000f3', '0193b3a0-7c4e-7a1b-9c3d-0000000000f4']);
});

/** A row as a first request of POST /_test/idem/a with body {"x":1} would leave it. */
function insertIdemRow(
    string $userId,
    string $key = IDEM_KEY,
    ?string $lockedUntil = null,
    string $expiresAt = '2027-01-16 06:00:00+00',
    ?int $status = null,
): void {
    $request = Request::create('/_test/idem/a', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"x":1}');

    DB::insert(
        "INSERT INTO idempotency_keys (user_id, key, route, request_hash, response_status, response_body, locked_until, expires_at)
         VALUES (?, ?, 'POST /_test/idem/a', decode(?, 'hex'), ?, ?, ?, ?)",
        [$userId, $key, Idempotency::requestHash($request), $status, $status === null ? null : '{"run":1}', $lockedUntil, $expiresAt],
    );
}
