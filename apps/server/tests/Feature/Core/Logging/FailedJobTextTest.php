<?php

declare(strict_types=1);

use App\Core\Health\HealthCheck;
use App\Core\Health\HealthReport;
use App\Core\Sample\Models\SampleDataRun;
use App\Core\Sample\SampleAction;
use App\Core\Sample\SampleRunFailed;
use Illuminate\Database\Connection;
use Illuminate\Database\DeadlockException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Tests\Support\FailedJobFixtures;

uses(RefreshDatabase::class);

/*
 * plan-WP-12, T11: a job that fails is written down in three places, and only one of them passes the allow-list of the log: the
 * table `failed_jobs`, what Horizon keeps in Valkey for its page (7 days), and the log file. Each holds what a repair needs
 * (class, code, broken rule, file, frames) and nothing that somebody typed. Two walls: PHP keeps no arguments in its exceptions
 * (`zend.exception_ignore_args`), and the text that is stored has none, whatever PHP kept. Each wall is tested alone.
 */

beforeEach(function (): void {
    $this->ini = [ini_get('zend.exception_ignore_args'), ini_get('zend.exception_string_param_max_len')];
    FailedJobFixtures::boot();
});

afterEach(function (): void {
    ini_set('zend.exception_ignore_args', (string) $this->ini[0]);
    ini_set('zend.exception_string_param_max_len', (string) $this->ini[1]);
    FailedJobFixtures::forget();
    foreach (['text_reader', 'text_writer'] as $name) {
        if (config("database.connections.{$name}") !== null) {
            $connection = DB::connection($name);
            while ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
        }
    }
    if (config('database.connections.text_writer') !== null) {
        DB::connection('text_writer')->statement('DROP TABLE IF EXISTS core_text_rows');
    }
    DB::purge('text_reader');
    DB::purge('text_writer');
});

/** A server whose php.ini keeps the arguments, as PHP does by itself. */
function failedJobArgumentsKept(): void
{
    ini_set('zend.exception_ignore_args', '0');
    ini_set('zend.exception_string_param_max_len', '15');
}

function failedJobOpen(string $pin, string $phone, string $reason): never
{
    throw new RuntimeException("no way in for {$phone}");
}

it('leaves nothing of the arguments of a failed call: no PIN, no phone number, no reason', function (bool $kept): void {
    if ($kept) {
        failedJobArgumentsKept();
    }
    // Letters in the PIN, so that no id or time can hold it by chance.
    $traces = FailedJobFixtures::failing(fn () => failedJobOpen('PIN904613', '01712345678', 'Zqxoffice: the family asked us'));

    foreach ($traces as $text) {
        expect($text)->toContain('RuntimeException', 'no way in for ********678', 'FailedJobTextTest.php', 'failedJobOpen')
            ->not->toContain('PIN904613')->not->toContain('1712345678')->not->toContain('Zqx');
    }
})->with(['PHP keeps them, the text alone must hold' => true, 'as the app runs' => false]);

it('leaves nothing of the row and the values of a write that failed', function (): void {
    failedJobArgumentsKept();
    DB::statement('CREATE TABLE core_text_rows (id integer PRIMARY KEY, reason text, CONSTRAINT core_text_rows_never CHECK (id < 0))');

    $traces = FailedJobFixtures::failing(fn () => DB::transaction(fn () => DB::table('core_text_rows')->insert(['id' => 1, 'reason' => "the family\nZqxoffice"])));

    foreach ($traces as $text) {
        expect($text)->toContain('SQLSTATE[23514]', 'core_text_rows_never', 'reason')
            ->not->toContain('Zqx')->not->toContain('the family')->not->toContain('Failing row');
    }
});

it('leaves nothing of a write that a full disk stops, nor of a search that fails', function (string $code, Closure $run): void {
    failedJobArgumentsKept();
    DB::unprepared("CREATE TABLE core_text_rows (id integer PRIMARY KEY, title text);
        CREATE FUNCTION core_text_full() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'could not extend file: No space left on device' USING ERRCODE = '53100'; END; $$;
        CREATE TRIGGER core_text_full BEFORE INSERT ON core_text_rows FOR EACH ROW EXECUTE FUNCTION core_text_full();");

    $traces = FailedJobFixtures::failing(fn () => DB::transaction($run));

    foreach ($traces as $text) {
        expect($text)->toContain("SQLSTATE[{$code}]", 'core_text_rows')->not->toContain('Zqx')->not->toContain('positive');
    }
})->with([
    'disk full' => ['53100', fn () => DB::table('core_text_rows')->insert(['id' => 1, 'title' => 'Zqxtest positive'])],
    'a search' => ['42703', fn () => DB::table('core_text_rows')->where('gone', 'ilike', '%Zqxtest positive%')->get()],
]);

it('leaves nothing of a write that lost against another one at REPEATABLE READ, wrapped as a deadlock', function (string $typed): void {
    failedJobArgumentsKept();
    $config = config('database.connections.'.config('database.default'));
    config(['database.connections.text_reader' => [...$config, 'isolation_level' => 'repeatable read'], 'database.connections.text_writer' => $config]);
    /** @var Connection $reader */
    $reader = DB::connection('text_reader');
    $writer = DB::connection('text_writer');
    $writer->statement('DROP TABLE IF EXISTS core_text_rows');
    $writer->statement('CREATE TABLE core_text_rows (id integer PRIMARY KEY, reason text)');
    $writer->insert('INSERT INTO core_text_rows (id) VALUES (1)');
    $thrown = null;
    $work = function () use ($reader, $writer, $typed, &$thrown): void {
        try {
            $reader->transaction(function () use ($reader, $writer, $typed): void {
                $reader->selectOne('SELECT * FROM core_text_rows WHERE id = 1');
                $writer->update('UPDATE core_text_rows SET reason = NULL WHERE id = 1');
                $reader->transaction(fn () => $reader->update('UPDATE core_text_rows SET reason = ? WHERE id = 1', [$typed]));
            }, 2);
        } catch (Throwable $e) {
            $thrown = $e;
            throw $e;
        }
    };

    $traces = FailedJobFixtures::failing($work);

    expect($thrown)->toBeInstanceOf(DeadlockException::class);
    foreach ($traces as $text) {
        expect($text)->toContain('SQLSTATE[40001]', 'could not serialize access', 'UPDATE core_text_rows SET reason = ?')
            ->not->toContain('Zqx')->not->toContain('the family');
    }
})->with(['one line' => 'Zqxoffice: the family asked us', 'two lines' => "Zqxoffice: the family\nasked us, the family"]);

it('stores no context that an exception carries along', function (): void {
    $traces = FailedJobFixtures::failing(fn () => throw new class('refused') extends RuntimeException
    {
        /** @return array<string, string> */
        public function context(): array
        {
            return ['typed' => 'Zqxoffice'];
        }
    });

    foreach ($traces as $text) {
        expect($text)->toContain('refused')->not->toContain('Zqx');
    }
});

it('names the cause behind an exception, each with its place', function (): void {
    $traces = FailedJobFixtures::failing(fn () => throw new LogicException('the outer one', 0, new DomainException('the cause')));

    foreach (['table', 'valkey'] as $where) {
        expect($traces[$where])->toContain('LogicException: the outer one', 'DomainException: the cause');
    }
});

it('gives no text of the database to those who take an exception as text: the health page, a failed sample run', function (): void {
    $lines = [];
    Log::listen(function ($line) use (&$lines): void {
        $lines[] = $line->message.' '.json_encode($line->context);
    });
    DB::statement('CREATE TABLE core_text_rows (id integer PRIMARY KEY, reason text, CONSTRAINT core_text_rows_never CHECK (id < 0))');
    $write = fn () => DB::transaction(fn () => DB::table('core_text_rows')->insert(['id' => 1, 'reason' => 'Zqxoffice']));
    $check = new readonly class($write) implements HealthCheck
    {
        public function __construct(private Closure $write) {}

        public function name(): string
        {
            return 'text';
        }

        public function run(): void
        {
            ($this->write)();
        }
    };
    (new HealthReport([$check]))->run();
    $failure = rescue($write, fn (Throwable $e): Throwable => $e, false);
    $run = (new SampleDataRun)->forceFill(['id' => '01a2ab93-e2fa-7ebc-b38c-ba1237a66f88', 'action' => SampleAction::Seed]);

    expect(implode("\n", $lines))->toContain('SQLSTATE[23514]')->not->toContain('Zqx')->not->toContain('Failing row')
        ->and((new SampleRunFailed($run, $failure))->getMessage())->toContain('SQLSTATE[23514]')->not->toContain('Zqx')->not->toContain('Failing row');
});

/** @param list<string> $command */
function failedJobPhp(array $command): string
{
    return Process::path(base_path())->timeout(60)
        ->run([PHP_BINARY, '-d', 'zend.exception_ignore_args=0', '-d', 'zend.exception_string_param_max_len=15', ...$command])->output();
}

describe('PHP keeps no arguments in its exceptions, whatever the php.ini of the server says', function (): void {
    $say = "echo PHP_EOL, 'args=', ini_get('zend.exception_ignore_args'), ' len=', ini_get('zend.exception_string_param_max_len');";

    it('in a request', function () use ($say): void {
        $request = "\$_SERVER['REQUEST_URI'] = '/up'; \$_SERVER['REQUEST_METHOD'] = 'GET'; \$_SERVER['HTTP_HOST'] = 'localhost'; require 'public/index.php'; ";

        expect(failedJobPhp(['-r', $request.$say]))->toContain('args=1 len=0');
    });

    it('in artisan, which starts every worker, Horizon and the scheduler', function () use ($say): void {
        expect(failedJobPhp(['artisan', 'tinker', "--execute={$say}"]))->toContain('args=1 len=0');
    });

    it('in a job of a worker', function (): void {
        $seen = null;
        FailedJobFixtures::failing(function () use (&$seen): void {
            $seen = ini_get('zend.exception_ignore_args').'/'.ini_get('zend.exception_string_param_max_len');
        });

        expect($seen)->toBe('1/0');
    });
});
