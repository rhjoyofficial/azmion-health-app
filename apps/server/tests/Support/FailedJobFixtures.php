<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Logging\AllowlistTap;
use Closure;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Redis as Valkey;

/**
 * A job that fails for real: it goes through Valkey and a worker, Horizon notes the failure, the table `failed_jobs` and a real
 * log file are written (plan-WP-12, T11). The keys in Valkey carry a prefix of this one test, so neither the worker of the
 * developer PC nor another test sees them.
 */
final class FailedJobFixtures
{
    public const string QUEUE = 'failed-job-text';

    private static string $prefix = '';

    /** Point the queue and Horizon at keys of this test. Call forget() afterwards. */
    public static function boot(): void
    {
        self::$prefix = 'dorodi-test-'.Str::uuid()->toString().':';
        config([
            'queue.default' => 'redis',
            'database.redis.options.prefix' => self::$prefix,
            'database.redis.horizon.options.prefix' => self::$prefix.'horizon:',
        ]);
        foreach (['redis', 'redis.connection', 'queue', 'queue.connection', 'queue.worker'] as $made) {
            app()->forgetInstance($made);
        }
        Redis::clearResolvedInstances();
    }

    public static function forget(): void
    {
        if (self::$prefix !== '') {
            $valkey = self::client();
            foreach (self::keys($valkey) as $key) {
                $valkey->unlink($key);
            }
            self::$prefix = '';
        }
    }

    /**
     * Run this work as a queued job that is tried once, and give back every trace the failure leaves.
     *
     * @param  Closure(): mixed  $work
     * @return array{table: string, valkey: string, log: string}
     */
    public static function failing(Closure $work): array
    {
        return self::traces(fn () => self::push($work));
    }

    /** @param  Closure(): mixed  $work */
    public static function push(Closure $work): void
    {
        FailedJobOfATest::$work = $work;
        Queue::connection('redis')->pushOn(self::QUEUE, new FailedJobOfATest);
        self::work(self::QUEUE);
    }

    /** @return array{table: string, valkey: string, log: string} */
    public static function traces(Closure $run): array
    {
        $path = storage_path('logs/failed-job-'.Str::uuid()->toString().'.log');
        config([
            'logging.channels.failed_job' => ['driver' => 'single', 'tap' => [AllowlistTap::class], 'path' => $path, 'level' => 'debug', 'replace_placeholders' => true],
            'logging.default' => 'failed_job',
        ]);
        Log::forgetChannel('failed_job');
        try {
            $run();

            return [
                'table' => DB::table('failed_jobs')->get()->map(fn (object $row): string => implode("\n", array_map(strval(...), (array) $row)))->implode("\n"),
                'valkey' => self::valkey(),
                'log' => is_file($path) ? (string) file_get_contents($path) : '',
            ];
        } finally {
            Log::forgetChannel('failed_job');
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public static function work(string $queues): void
    {
        Artisan::call('queue:work', ['connection' => 'redis', '--queue' => $queues, '--stop-when-empty' => true, '--tries' => 1]);
    }

    /** Everything this test left in Valkey, keys and values: the lists of the queue and what Horizon keeps for its page. */
    public static function valkey(): string
    {
        $valkey = self::client();
        $all = [];
        foreach (self::keys($valkey) as $key) {
            $all[$key] = match ($valkey->type($key)) {
                Valkey::REDIS_HASH => $valkey->hGetAll($key),
                Valkey::REDIS_ZSET => $valkey->zRange($key, 0, -1),
                Valkey::REDIS_LIST => $valkey->lRange($key, 0, -1),
                Valkey::REDIS_SET => $valkey->sMembers($key),
                default => $valkey->get($key),
            };
        }

        return print_r($all, true);
    }

    /** @return list<string> */
    private static function keys(Valkey $valkey): array
    {
        $keys = [];
        $at = null;
        do {
            array_push($keys, ...($valkey->scan($at, self::$prefix.'*', 1000) ?: []));
        } while ($at > 0);

        return $keys;
    }

    /** A connection without a prefix: it sees the keys as they lie in Valkey. */
    private static function client(): Valkey
    {
        $valkey = new Valkey;
        $valkey->connect(config()->string('database.redis.default.host'), (int) config('database.redis.default.port'));
        if (is_string(config('database.redis.default.password'))) {
            $valkey->auth(config('database.redis.default.password'));
        }
        $valkey->select((int) config('database.redis.default.database'));

        return $valkey;
    }
}
