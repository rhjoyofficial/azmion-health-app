<?php

declare(strict_types=1);

use App\Core\Health\HealthCheck;
use App\Core\Health\HealthReport;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

function fakeCheck(string $name, bool $passes): HealthCheck
{
    return new class($name, $passes) implements HealthCheck
    {
        public function __construct(private string $checkName, private bool $passes) {}

        public function name(): string
        {
            return $this->checkName;
        }

        public function run(): void
        {
            if (! $this->passes) {
                throw new RuntimeException('secret detail that must never reach the answer');
            }
        }
    };
}

/**
 * @param  array<string, bool>  $checks  name => passes
 */
function useFakeChecks(array $checks): void
{
    $fakes = [];
    foreach ($checks as $name => $passes) {
        $fakes[] = fakeCheck($name, $passes);
    }

    app()->instance(HealthReport::class, new HealthReport($fakes));
}

beforeEach(function () {
    foreach (['health', 'health:ok:127.0.0.1', 'health:fail:127.0.0.1'] as $key) {
        RateLimiter::clear($key);
    }
});

it('answers 200 with every check ok when all pass', function (string $url) {
    useFakeChecks(['database' => true, 'cache' => true]);

    $this->getJson($url)
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('status', 'ok')
        ->assertJsonPath('checks.database.status', 'ok')
        ->assertJsonPath('checks.cache.status', 'ok')
        ->assertJsonStructure(['status', 'checks' => ['database' => ['status', 'ms']], 'version']);
})->with(['/api/v1/health']);

it('answers 503 and marks only the failing check', function () {
    useFakeChecks(['database' => true, 'storage' => false, 'mail' => true]);

    $this->getJson('/api/v1/health')
        ->assertStatus(503)
        ->assertJsonPath('status', 'fail')
        ->assertJsonPath('checks.database.status', 'ok')
        ->assertJsonPath('checks.storage.status', 'fail')
        ->assertJsonPath('checks.mail.status', 'ok');
});

it('never shows the error text of a failing check', function () {
    useFakeChecks(['storage' => false]);

    $body = $this->getJson('/api/v1/health')->getContent();

    expect($body)->not->toContain('secret detail');
});

it('limits requests per minute', function () {
    useFakeChecks(['database' => true]);
    config(['health.rate_limit_per_minute' => 3]);

    foreach (range(1, 3) as $ignored) {
        $this->getJson('/api/v1/health')->assertOk();
    }

    $this->getJson('/api/v1/health')->assertStatus(429);
});

it('runs the configured checks in the documented order', function () {
    $names = array_map(
        fn (string $class): string => app($class)->name(),
        config()->array('health.checks'),
    );

    expect($names)->toBe(['database', 'database_log', 'cache', 'queue', 'storage', 'scanner', 'mail', 'realtime', 'calls', 'file_references', 'critical_alerts', 'film_room', 'film_cutter', 'money_night', 'danger_words', 'late_complaints', 'ai', 'calls_look', 'recordings', 'instant_queue', 'retention', 'backups', 'seal_lists', 'table_parts']);
});

it('hides the answer from callers without the right token', function (?string $header) {
    useFakeChecks(['database' => true]);
    config(['health.token' => 'right-token']);

    $headers = $header === null ? [] : ['X-Health-Token' => $header];

    $this->getJson('/api/v1/health', $headers)->assertNotFound();
    $this->getJson('/health', $headers)->assertNotFound();
})->with(['no header' => null, 'wrong token' => 'wrong-token', 'empty token' => '']);

it('answers callers that send the right token', function () {
    useFakeChecks(['database' => true]);
    config(['health.token' => 'right-token']);

    $this->getJson('/api/v1/health', ['X-Health-Token' => 'right-token'])->assertOk();
});

it('is closed outside the local PC and tests when no token is set', function () {
    useFakeChecks(['database' => true]);
    config(['health.token' => null]);
    app()->detectEnvironment(fn (): string => 'production');

    $this->getJson('/api/v1/health')->assertNotFound();
});

it('reuses results for a few seconds instead of re-running the checks', function () {
    $counter = new class implements HealthCheck
    {
        public int $runs = 0;

        public function name(): string
        {
            return 'database';
        }

        public function run(): void
        {
            $this->runs++;
        }
    };
    app()->instance(HealthReport::class, new HealthReport([$counter]));

    $this->getJson('/api/v1/health')->assertOk();
    $this->getJson('/api/v1/health')->assertOk();

    expect($counter->runs)->toBe(1);
});

it('answers a repeat call from the cache through a store that serializes, like Valkey does', function () {
    // The array store keeps objects as they are and hid a 500 here (verifier, 9 Dec).
    // The file store serializes like the real redis store and obeys cache.serializable_classes.
    config(['cache.default' => 'file']);
    Cache::store('file')->forget('health:report');
    useFakeChecks(['database' => true, 'storage' => false]);

    $first = $this->getJson('/api/v1/health');
    $second = $this->getJson('/api/v1/health');

    $first->assertStatus(503);
    $second->assertStatus(503)
        ->assertJsonPath('checks.database.status', 'ok')
        ->assertJsonPath('checks.storage.status', 'fail');
});

it('does not let callers without a token use up the token holder\'s allowance', function () {
    // Verifier, 9 Dec: a no-token burst made the next right-token call answer 429.
    useFakeChecks(['database' => true]);
    config(['health.token' => 'right-token', 'health.rate_limit_per_minute' => 3]);

    foreach (range(1, 5) as $ignored) {
        $this->getJson('/api/v1/health')->assertNotFound();
    }

    $this->getJson('/api/v1/health', ['X-Health-Token' => 'right-token'])->assertOk();
});

it('stops token guessing: after too many wrong tokens even the right one gets 404 for a minute', function () {
    // Security review, 9 Dec: wrong-token attempts must be limited, without revealing the route.
    useFakeChecks(['database' => true]);
    config(['health.token' => 'right-token', 'health.failed_tokens_per_minute' => 3]);

    foreach (range(1, 3) as $ignored) {
        $this->getJson('/api/v1/health', ['X-Health-Token' => 'wrong-token'])->assertNotFound();
    }

    $this->getJson('/api/v1/health', ['X-Health-Token' => 'right-token'])->assertNotFound();
});

it('limits callers with the right token too', function () {
    useFakeChecks(['database' => true]);
    config(['health.token' => 'right-token', 'health.rate_limit_per_minute' => 2]);
    $headers = ['X-Health-Token' => 'right-token'];

    $this->getJson('/api/v1/health', $headers)->assertOk();
    $this->getJson('/api/v1/health', $headers)->assertOk();
    $this->getJson('/api/v1/health', $headers)->assertStatus(429)->assertHeader('Retry-After');
});

it('really reads the cache through a serializing store instead of re-running the checks', function () {
    // Verifier nit, 9 Dec: a 503 twice would also pass if every cache read failed silently.
    config(['cache.default' => 'file']);
    Cache::store('file')->forget('health:report');
    $counter = new class implements HealthCheck
    {
        public int $runs = 0;

        public function name(): string
        {
            return 'database';
        }

        public function run(): void
        {
            $this->runs++;
        }
    };
    app()->instance(HealthReport::class, new HealthReport([$counter]));

    $this->getJson('/api/v1/health')->assertOk();
    $this->getJson('/api/v1/health')->assertOk();

    expect($counter->runs)->toBe(1);
});

/**
 * Cache (Valkey) down: every cache call throws, including the rate limiter's.
 */
function breakTheCache(): void
{
    Cache::extend('broken', fn () => Cache::repository(new class implements Store
    {
        public function get($key): mixed
        {
            throw new RuntimeException('cache down');
        }

        public function many(array $keys): array
        {
            throw new RuntimeException('cache down');
        }

        public function put($key, $value, $seconds): bool
        {
            throw new RuntimeException('cache down');
        }

        public function putMany(array $values, $seconds): bool
        {
            throw new RuntimeException('cache down');
        }

        public function increment($key, $value = 1): int|bool
        {
            throw new RuntimeException('cache down');
        }

        public function decrement($key, $value = 1): int|bool
        {
            throw new RuntimeException('cache down');
        }

        public function forever($key, $value): bool
        {
            throw new RuntimeException('cache down');
        }

        public function forget($key): bool
        {
            throw new RuntimeException('cache down');
        }

        public function flush(): bool
        {
            throw new RuntimeException('cache down');
        }

        public function touch($key, $seconds): bool
        {
            throw new RuntimeException('cache down');
        }

        public function getPrefix(): string
        {
            return '';
        }
    }));
    config([
        'cache.stores.broken' => ['driver' => 'broken'],
        'cache.default' => 'broken',
        'cache.limiter' => 'broken',
    ]);
    app()->forgetInstance(Illuminate\Cache\RateLimiter::class);
    RateLimiter::clearResolvedInstance(Illuminate\Cache\RateLimiter::class);
}

it('answers 503 naming the cache, not 500, when the cache is down', function () {
    // Verifier round 3, 9 Dec: the rate limiter threw before any check ran.
    useFakeChecks(['database' => true, 'cache' => false]);
    config(['health.token' => 'right-token']);
    breakTheCache();

    $this->getJson('/api/v1/health', ['X-Health-Token' => 'right-token'])
        ->assertStatus(503)
        ->assertJsonPath('checks.database.status', 'ok')
        ->assertJsonPath('checks.cache.status', 'fail');
    $this->getJson('/api/v1/health', ['X-Health-Token' => 'wrong-token'])->assertNotFound();
    $this->getJson('/api/v1/health')->assertNotFound();
});

it('has one health route, outside the web group so a session store outage cannot break it', function () {
    // Verifier round 4, 9 Dec: web /health died with the Valkey session before any health code ran.
    useFakeChecks(['database' => true]);
    config(['health.token' => 'right-token']);

    expect(Route::has('api.health'))->toBeTrue()
        ->and(Route::has('health'))->toBeFalse();
    $this->getJson('/health', ['X-Health-Token' => 'right-token'])->assertNotFound();
});

it('keeps limiting wrong tokens while the cache is down', function () {
    // Security review, 9 Dec: the counts lived in Valkey, so guessing went unlimited during an outage.
    useFakeChecks(['database' => true, 'cache' => false]);
    config(['health.token' => 'right-token', 'health.failed_tokens_per_minute' => 3]);
    breakTheCache();

    foreach (range(1, 3) as $ignored) {
        $this->getJson('/api/v1/health', ['X-Health-Token' => 'wrong-token'])->assertNotFound();
    }

    $this->getJson('/api/v1/health', ['X-Health-Token' => 'right-token'])->assertNotFound();
});
