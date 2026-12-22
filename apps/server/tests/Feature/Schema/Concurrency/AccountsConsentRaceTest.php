<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Crypto\BlindIndex;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Actions\Consent\DeletionOnWithdrawal;
use App\Modules\Accounts\Actions\Consent\DraftConsentText;
use App\Modules\Accounts\Actions\Consent\PublishConsentText;
use App\Modules\Accounts\Actions\Consent\WithdrawConsent;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Actions\RecordConsentTicks;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountsProblem;
use Carbon\CarbonImmutable;
use Database\Seeders\Accounts\ConsentDocumentSeeder;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\RaceTurn;

/*
 * The races of WP-08 group C (consent), in a file of its own (the wave rule): the real Actions in forked children, each on
 * its own connection, one after the other's write (RaceTurn), at both isolation levels, with real commits. The pattern
 * and the cleanup are the ones of AccountsRaceTest (copied, not called: a parallel process may not have loaded that
 * file). Helpers carry the prefix consentRace (Pest helpers are global).
 */

const CONSENT_RACE_LEVELS = ['READ COMMITTED', 'REPEATABLE READ'];
const CONSENT_RACE_CHILD = 'consent_race_child';

function consentRacePdo(string $name): PDO
{
    config(["database.connections.{$name}" => config('database.connections.'.config('database.default'))]);
    DB::purge($name);
    $pdo = DB::connection($name)->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

/** @param  list<mixed>  $params */
function consentRaceValue(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}

/**
 * Runs $make in a committed transaction on the fixture connection, with the factories writing there.
 *
 * @template T
 *
 * @param  Closure(): T  $make
 * @return T
 */
function consentRaceCommitted(Closure $make): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('consent_race');
    try {
        return DB::connection('consent_race')->transaction($make);
    } finally {
        DB::setDefaultConnection($default);
    }
}

function consentRaceCleanup(PDO $pdo, string $marker): void
{
    $pdo->exec("SET lock_timeout = '0'");
    $pdo->exec('SET session_replication_role = replica');
    $tables = $pdo->query("SELECT c.relname FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
        WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid")->execute([$marker]);
    }
    $pdo->exec('DELETE FROM setting_definitions');
    $pdo->exec('SET session_replication_role = DEFAULT');
}

/** The child side: never returns. Keeps every inherited PDO alive (closing one would end the parent's session). */
function consentRaceChild(mixed $socket, Closure $work): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = 'error: no result';
    try {
        DB::setDefaultConnection(CONSENT_RACE_CHILD);
        DB::connection(CONSENT_RACE_CHILD)->statement("SET lock_timeout = '10s'");
        app()->forgetScopedInstances();
        app()->instance(StepUpGate::class, new class implements StepUpGate
        {
            public function isFresh(): bool
            {
                return true;
            }
        });
        app()->instance(DeletionOnWithdrawal::class, consentRaceDeletions());
        fwrite($socket, 'ready');
        fread($socket, 1);
        try {
            $work();
            $result = 'ok';
        } catch (AccountsProblem $problem) {
            $result = $problem->problem;
        } catch (NotFoundHttpException) {
            $result = 'not_found';
        }
    } catch (Throwable $e) {
        $result = 'error: '.$e::class.': '.str_replace("\n", ' ', $e->getMessage()).' at '.$e->getFile().':'.$e->getLine();
    } finally {
        fwrite($socket, $result);
        fflush($socket);
        posix_kill(posix_getpid(), SIGKILL);
    }
    exit(1); // not reached
}

/**
 * $first runs in a transaction that stays open for a moment after its write; $second starts once that write is done.
 *
 * @return array{0: string, 1: string} what each child answered: 'ok', a problem code, 'not_found' or 'error: ...'
 */
function consentRaceInTurn(string $isolation, Closure $first, Closure $second): array
{
    $config = config('database.connections.'.config('database.default'));
    $config['isolation_level'] = strtolower($isolation);
    config(['database.connections.'.CONSENT_RACE_CHILD => $config]);
    $turn = RaceTurn::path();
    $works = [
        fn () => DB::transaction(function () use ($first, $turn): void {
            $first();
            RaceTurn::signal($turn);
            usleep(300_000);
        }),
        function () use ($second, $turn): void {
            RaceTurn::await($turn);
            $second();
        },
    ];

    $children = [];
    foreach ($works as $work) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = $pair === false ? -1 : pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('consentRaceInTurn: no child');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            consentRaceChild($pair[1], $work);
        }
        fclose($pair[1]);
        $children[$pid] = $pair[0];
    }
    foreach ($children as $socket) {
        fread($socket, 5);
    }
    foreach ($children as $socket) {
        fwrite($socket, 'g');
    }
    $results = [];
    foreach ($children as $pid => $socket) {
        $results[] = trim((string) stream_get_contents($socket));
        fclose($socket);
        pcntl_waitpid($pid, $status);
    }
    RaceTurn::cleanUp($turn);

    return $results;
}

/** The data-rights side of a withdrawal, as group D's Action will do it: one open deletion request a person, or cancelled. */
function consentRaceDeletions(): DeletionOnWithdrawal
{
    return new class implements DeletionOnWithdrawal
    {
        public function open(User $actor, string $personId): void
        {
            DataRightsRequest::factory()->fromConsentWithdrawal()->create(['person_id' => $personId, 'requested_by' => $actor->id, 'type' => 'deletion']);
        }

        public function cancel(User $actor, string $personId): void
        {
            DB::table('data_rights_requests')->where('person_id', $personId)->where('origin', 'consent_withdrawal')->where('status', 'received')
                ->update(['status' => 'cancelled']);
        }
    };
}

/** A committed patient with both sign-up consents given a minute ago. @return array{0: User, 1: Person} */
function consentRacePatient(): array
{
    return consentRaceCommitted(function (): array {
        $phone = '+88017'.random_int(10000000, 99999999);
        $user = User::factory()->create(['phone_enc' => $phone, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $phone)]);
        $person = Person::factory()->create(['user_id' => $user->id]);
        foreach (app(ConsentStatus::class)->current('bn') as $document) {
            DB::table('consent_records')->insert([
                'id' => (string) Str::uuid7(), 'person_id' => $person->id, 'given_by_user_id' => $user->id, 'method' => 'in_app_tick', 'consent_document_id' => $document->getKey(),
                'action' => 'given', 'context' => 'signup', 'recorded_at' => CarbonImmutable::now()->subMinute()->format('Y-m-d H:i:s.uP'),
            ]);
        }

        return [$user->refresh(), $person];
    });
}

/** A committed admin, and version 2 of `signup_required` as a pair of drafts when $drafts. */
function consentRaceAdmin(bool $drafts): User
{
    return consentRaceCommitted(function () use ($drafts): User {
        $admin = User::factory()->kind('staff')->create();
        foreach ($drafts ? ['bn', 'en'] : [] as $locale) {
            DB::table('consent_documents')->insert(['id' => (string) Str::uuid7(), 'key' => 'signup_required', 'audience' => 'patient', 'purposes' => '{terms,privacy,recording,ai_listening}',
                'version' => 2, 'locale' => $locale, 'title' => 'New', 'body' => 'New text', 'signup_tick' => 1, 'is_required' => true, 'status' => 'draft']);
        }

        return $admin->refresh();
    });
}

/** @return list<string> 'version locale status' of every row of `signup_required` */
function consentRaceTexts(PDO $pdo): array
{
    return $pdo->query("SELECT version || ' ' || locale || ' ' || status FROM consent_documents WHERE key = 'signup_required' ORDER BY version, locale")->fetchAll(PDO::FETCH_COLUMN);
}

beforeEach(function (): void {
    $this->marker = (string) Str::uuid7();
    $this->clock = TestClock::install(CarbonImmutable::now('UTC')->addSecond()->startOfSecond()->format('Y-m-d H:i:s'));
    $this->a = consentRacePdo('consent_race');
    $pdo = $this->a;
    $marker = $this->marker;
    // After the test's own transaction has rolled back, so nothing it holds is in the way.
    $this->beforeApplicationDestroyed(fn () => consentRaceCleanup($pdo, $marker));
    consentRaceCommitted(function (): void {
        (new SettingDefinitionSeeder)->run();
        (new ConsentDocumentSeeder)->run();
    });
});

it('withdrawing the required tick against accepting it again: the consent, the flag and the deletion request always agree', function (string $goesFirst, string $isolation): void {
    [$user, $person] = consentRacePatient();
    $moves = [
        'withdraw' => fn () => app(WithdrawConsent::class)->handle($user, $person->id, 'signup_required'),
        'accept' => fn () => app(RecordConsentTicks::class)->handle($user, $person->id, ['signup_required' => true], ['signup_required' => 1], 'bn', 'reconsent', null),
    ];
    $goesSecond = $goesFirst === 'withdraw' ? 'accept' : 'withdraw';
    // The second one is written a second later: the newest row is the answer that holds.
    $second = function () use ($moves, $goesSecond): void {
        TestClock::install(CarbonImmutable::now('UTC')->addSecond()->format('Y-m-d H:i:s'));
        $moves[$goesSecond]();
    };

    $results = consentRaceInTurn($isolation, $moves[$goesFirst], $second);

    $state = consentRaceValue($this->a, "SELECT action FROM consent_current WHERE person_id = ? AND key = 'signup_required' AND purpose IS NULL", [$person->id]);
    $flag = consentRaceValue($this->a, 'SELECT consent_check_due FROM users WHERE id = ?', [$user->id]);
    $open = (int) consentRaceValue($this->a, "SELECT count(*) FROM data_rights_requests WHERE person_id = ? AND type = 'deletion' AND status = 'received'", [$person->id]);
    expect($results)->toBe(['ok', 'ok'])
        ->and([$state, $flag, $open])->toBe($goesSecond === 'accept' ? ['given', false, 0] : ['withdrawn', true, 1]);
})->with(['withdraw', 'accept'])->with(CONSENT_RACE_LEVELS);

it('two admins publishing the same draft: one wins, the other is told it is published, and one text a language stands', function (string $isolation): void {
    $admin = consentRaceAdmin(drafts: true);
    [$patient] = consentRacePatient();
    $publish = fn () => app(PublishConsentText::class)->handle($admin, 'signup_required', 2, 'Signed off');

    $results = consentRaceInTurn($isolation, $publish, $publish);

    expect($results)->toBe(['ok', 'consent_text_frozen'])
        ->and(consentRaceTexts($this->a))->toBe(['1 bn retired', '1 en retired', '2 bn published', '2 en published'])
        ->and((int) consentRaceValue($this->a, "SELECT count(*) FROM audit_logs WHERE action = 'consent_text.published' AND id >= ?", [$this->marker]))->toBe(1)
        // The job of the one that won ran after its commit.
        ->and(consentRaceValue($this->a, 'SELECT consent_check_due FROM users WHERE id = ?', [$patient->id]))->toBeTrue();
})->with(CONSENT_RACE_LEVELS);

it('two admins starting a new version at once: one pair of drafts', function (string $isolation): void {
    consentRaceAdmin(drafts: false);
    $draft = fn () => app(DraftConsentText::class)->handle('signup_required', ['terms', 'privacy', 'recording', 'ai_listening'], 'New', 'New text', 'The lawyer sent it');

    $results = consentRaceInTurn($isolation, $draft, $draft);

    expect($results)->toBe(['ok', 'consent_draft_open'])
        ->and(consentRaceTexts($this->a))->toBe(['1 bn published', '1 en published', '2 bn draft', '2 en draft']);
})->with(CONSENT_RACE_LEVELS);
