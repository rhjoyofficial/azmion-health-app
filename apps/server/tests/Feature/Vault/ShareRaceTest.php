<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Actions\Access\HideItem;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\DoctorShare;
use App\Modules\Accounts\Support\DoctorShares;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Vault\Actions\Shares\ExtendShare;
use App\Modules\Vault\Actions\Shares\ShareEnd;
use App\Modules\Vault\Actions\Shares\ShareItemsWithDoctor;
use App\Modules\Vault\Actions\Shares\StopShare;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\VaultProblem;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\RaceDoctors;
use Tests\Support\RaceTurn;

/*
 * The races of a share (plan-WP-18 decisions 28, 39 to 43): whichever of two writers is first, no share is live on a hidden paper,
 * a stop is never lost to an extension, and one paper has one live share with one doctor. The real Actions in forked children,
 * each on its own connection, with real commits, at READ COMMITTED and REPEATABLE READ; the first holds its open transaction
 * when the second starts (RaceTurn). The pattern of AccountsBRaceTest, under the prefix shareRace. "Share against delete" is
 * added at the stitching: deleting is another group's Action.
 */

const SHARE_RACE_LEVELS = ['READ COMMITTED', 'REPEATABLE READ'];

const SHARE_RACE_MAIN = 'share_race_main';

const SHARE_RACE_CHILD = 'share_race_child';

/** Runs $make in a committed transaction, with the factories and the Actions writing there. */
function shareRaceCommitted(Closure $make): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection(SHARE_RACE_MAIN);
    try {
        return DB::connection(SHARE_RACE_MAIN)->transaction($make);
    } finally {
        DB::setDefaultConnection($default);
    }
}

/** Removes every committed row from the marker on, triggers off for this session only. */
function shareRaceCleanup(PDO $pdo, string $marker): void
{
    $pdo->exec("SET lock_timeout = '0'");
    $pdo->exec('SET session_replication_role = replica');
    $tables = $pdo->query("SELECT c.relname FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
        WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition")->fetchAll(PDO::FETCH_COLUMN);
    RaceDoctors::delete($pdo, $marker);
    foreach ($tables as $table) {
        $pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid")->execute([$marker]);
    }
    $pdo->exec('SET session_replication_role = DEFAULT');
}

/**
 * $first writes inside an open transaction, then $second starts; the first commits 0.7 seconds later.
 *
 * @return array{0: string, 1: string} what each child answered
 */
function shareRaceSecondWaits(string $isolation, Closure $first, Closure $second): array
{
    $config = config('database.connections.'.config('database.default'));
    $config['isolation_level'] = strtolower($isolation);
    config(['database.connections.'.SHARE_RACE_CHILD => $config]);
    $turn = RaceTurn::path();
    $works = [
        fn () => DB::transaction(function () use ($first, $turn): void {
            $first();
            RaceTurn::signal($turn);
            usleep(700_000);
        }),
        function () use ($second, $turn): void {
            // Loading the classes takes longer than the first child waits: before the turn, not inside it.
            array_map(app(...), [ShareItemsWithDoctor::class, ExtendShare::class, StopShare::class, HideItem::class]);
            RaceTurn::await($turn);
            $second();
        },
    ];

    $children = [];
    foreach ($works as $work) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = $pair === false ? -1 : pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('shareRaceSecondWaits: no child');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            shareRaceChild($pair[1], $work);
        }
        fclose($pair[1]);
        $children[$pid] = $pair[0];
    }
    $answers = [];
    foreach ($children as $pid => $socket) {
        $answers[] = trim((string) stream_get_contents($socket));
        fclose($socket);
        pcntl_waitpid($pid, $status);
    }
    RaceTurn::cleanUp($turn);

    return [$answers[0], $answers[1]];
}

/** The child side: never returns. Keeps every inherited PDO alive (closing one would end the parent's session). */
function shareRaceChild(mixed $socket, Closure $work): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $answer = 'error: no result';
    try {
        DB::setDefaultConnection(SHARE_RACE_CHILD);
        DB::connection(SHARE_RACE_CHILD)->statement("SET lock_timeout = '10s'");
        app()->forgetScopedInstances();
        $work();
        $answer = 'ok';
    } catch (VaultProblem $problem) {
        $answer = $problem->problem;
    } catch (NotFoundHttpException) {
        $answer = 'not_found';
    } catch (Throwable $e) {
        $answer = 'error: '.$e::class.': '.str_replace("\n", ' ', $e->getMessage()).' at '.$e->getFile().':'.$e->getLine();
    } finally {
        fwrite($socket, $answer);
        fflush($socket);
        posix_kill(posix_getpid(), SIGKILL);
    }
    exit(1); // not reached
}

/** @return list<DoctorShare> the live shares, as committed */
function shareRaceLive(): array
{
    return shareRaceCommitted(fn (): array => app(DoctorShares::class)->live(test()->personId));
}

function shareRaceShare(int $hours = 24): Closure
{
    return fn () => app(ShareItemsWithDoctor::class)->handle(test()->user, test()->personId, [test()->itemId], test()->doctorId, ShareEnd::inHours($hours));
}

function shareRaceHide(): Closure
{
    return fn () => app(HideItem::class)->handle(test()->user, test()->personId, 'vault_item', test()->itemId);
}

/** Karim shared the paper before the race. @return string the grant */
function shareRaceShared(): string
{
    shareRaceCommitted(shareRaceShare());
    app()->forgetScopedInstances();

    return shareRaceLive()[0]->id;
}

beforeEach(function (): void {
    $this->marker = (string) Str::uuid7();
    TestClock::install(CarbonImmutable::now('UTC')->addSecond()->startOfSecond()->format('Y-m-d H:i:s'));
    config(['database.connections.'.SHARE_RACE_MAIN => config('database.connections.'.config('database.default'))]);
    DB::purge(SHARE_RACE_MAIN);
    shareRaceCommitted(function (): void {
        (new SettingDefinitionSeeder)->run();
        (new NotificationTemplateSeeder)->run();
        $this->user = User::factory()->create();
        $person = Person::factory()->create(['user_id' => $this->user->id]);
        $this->personId = $person->id;
        $this->itemId = VaultItem::factory()->create(['person_id' => $person->id, 'uploaded_by' => $this->user->id])->id;
        $this->doctorId = Doctor::factory()->create()->id;
    });
    // Its key is no uuid, so the marker cleanup does not find it; after the test's own transaction has rolled back.
    $pdo = DB::connection(SHARE_RACE_MAIN)->getPdo();
    $this->beforeApplicationDestroyed(fn () => $pdo->exec('DELETE FROM setting_definitions'));
});

afterEach(function (): void {
    shareRaceCleanup(DB::connection(SHARE_RACE_MAIN)->getPdo(), $this->marker);
});

it('the share is first, the hide waits: the hide ends the share it could not see before', function (string $isolation): void {
    $answers = shareRaceSecondWaits($isolation, shareRaceShare(), shareRaceHide());

    expect($answers)->toBe(['ok', 'ok'])->and(shareRaceLive())->toBe([]);
})->with(SHARE_RACE_LEVELS);

it('the hide is first, the share waits: refused, and nothing is given', function (string $isolation): void {
    $answers = shareRaceSecondWaits($isolation, shareRaceHide(), shareRaceShare());

    expect($answers)->toBe(['ok', 'hidden_item'])->and(shareRaceLive())->toBe([]);
})->with(SHARE_RACE_LEVELS);

it('an extension against a hide, in both orders: no share is left on the hidden paper', function (bool $hideFirst, string $isolation): void {
    $grant = shareRaceShared();
    $extend = fn () => app(ExtendShare::class)->handle($this->user, $this->personId, $grant, ShareEnd::inHours(72));

    $answers = $hideFirst
        ? shareRaceSecondWaits($isolation, shareRaceHide(), $extend)
        : shareRaceSecondWaits($isolation, $extend, shareRaceHide());

    expect($answers)->toBe(['ok', $hideFirst ? 'share_ended' : 'ok'])->and(shareRaceLive())->toBe([]);
})->with(['the hide is first' => [true], 'the extension is first' => [false]])->with(SHARE_RACE_LEVELS);

it('a stop against an extension, in both orders: the share is over, though the extension gave it a new id', function (bool $stopFirst, string $isolation): void {
    $grant = shareRaceShared();
    $extend = fn () => app(ExtendShare::class)->handle($this->user, $this->personId, $grant, ShareEnd::inHours(72));
    $stop = fn () => app(StopShare::class)->handle($this->user, $this->personId, $grant);

    $answers = $stopFirst ? shareRaceSecondWaits($isolation, $stop, $extend) : shareRaceSecondWaits($isolation, $extend, $stop);

    expect($answers)->toBe(['ok', $stopFirst ? 'share_ended' : 'ok'])->and(shareRaceLive())->toBe([]);
})->with(['the stop is first' => [true], 'the extension is first' => [false]])->with(SHARE_RACE_LEVELS);

it('a stop from an old page against the next extension, in both orders: nothing is open at the end', function (bool $stopFirst, string $isolation): void {
    $old = shareRaceShared();
    $extend = fn (string $grant, int $hours) => app(ExtendShare::class)->handle($this->user, $this->personId, $grant, ShareEnd::inHours($hours));
    shareRaceCommitted(fn () => $extend($old, 72));
    app()->forgetScopedInstances();
    $now = shareRaceLive()[0]->id;
    $stop = fn () => app(StopShare::class)->handle($this->user, $this->personId, $old);
    $longer = fn () => $extend($now, 168);

    $answers = $stopFirst ? shareRaceSecondWaits($isolation, $stop, $longer) : shareRaceSecondWaits($isolation, $longer, $stop);

    expect($now)->not->toBe($old)
        ->and($answers)->toBe(['ok', $stopFirst ? 'share_ended' : 'ok'])
        ->and(shareRaceLive())->toBe([]);
})->with(['the stop is first' => [true], 'the extension is first' => [false]])->with(SHARE_RACE_LEVELS);

it('two extensions of one share at once: the second hears that the end has changed', function (string $isolation): void {
    $grant = shareRaceShared();
    $extend = fn (int $hours): Closure => fn () => app(ExtendShare::class)->handle($this->user, $this->personId, $grant, ShareEnd::inHours($hours));

    $answers = shareRaceSecondWaits($isolation, $extend(72), $extend(168));

    $live = shareRaceLive();
    expect($answers)->toBe(['ok', 'share_end_changed'])
        ->and($live)->toHaveCount(1)
        ->and($live[0]->endsAt->equalTo(CarbonImmutable::now()->addHours(72)))->toBeTrue();
})->with(SHARE_RACE_LEVELS);

it('two shares of one paper with one doctor at once: one share, with the later end', function (string $isolation): void {
    $answers = shareRaceSecondWaits($isolation, shareRaceShare(24), shareRaceShare(72));

    $live = shareRaceLive();
    expect($answers)->toBe(['ok', 'ok'])
        ->and($live)->toHaveCount(1)
        ->and($live[0]->endsAt->equalTo(CarbonImmutable::now()->addHours(72)))->toBeTrue();
})->with(SHARE_RACE_LEVELS);

it('leaves no doctor behind for the tests after it, also one whose random id is older than this test', function (): void {
    shareRaceCommitted(fn () => Doctor::factory()->create(['id' => '00000000-0000-4000-8000-000000000001', 'full_name' => 'Abul Kalam']));
    $pdo = DB::connection(SHARE_RACE_MAIN)->getPdo();

    shareRaceCleanup($pdo, $this->marker);

    expect((int) $pdo->query('SELECT count(*) FROM doctors')->fetchColumn())->toBe(0);
});
