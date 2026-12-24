<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Crypto\BlindIndex;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Actions\Consent\DeletionOnWithdrawal;
use App\Modules\Accounts\Actions\Consent\DraftConsentText;
use App\Modules\Accounts\Actions\Consent\PublishConsentText;
use App\Modules\Accounts\Actions\Consent\RenewConsent;
use App\Modules\Accounts\Actions\Consent\SetAiListening;
use App\Modules\Accounts\Actions\Consent\UpdateConsentDraft;
use App\Modules\Accounts\Actions\Consent\WithdrawConsent;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Actions\RecordConsentTicks;
use App\Modules\Accounts\Http\Middleware\EnsureConsentCurrent;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountPermissions;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Foundation\Support\AuthProblem;
use Carbon\CarbonImmutable;
use Database\Seeders\Accounts\ConsentDocumentSeeder;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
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
        } catch (AccountsProblem|AuthProblem $problem) {
            $result = $problem->problem;
        } catch (StaleWrite) {
            $result = 'stale_write';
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

/** A committed dependant of $holder with the required consent given by the holder a minute ago. */
function consentRaceChildOf(User $holder, Person $own): Person
{
    return consentRaceCommitted(function () use ($holder, $own): Person {
        $group = FamilyGroup::factory()->create();
        FamilyMember::factory()->holder()->create(['family_group_id' => $group->id, 'person_id' => $own->id]);
        $child = Person::factory()->dependant()->create(['created_by' => $holder->id]);
        FamilyMember::factory()->dependant()->create(['family_group_id' => $group->id, 'person_id' => $child->id]);
        consentRaceRow($child->id, $holder->id, 'given', 60);

        return $child;
    });
}

/** A row on the published Bangla text of `signup_required`, $secondsAgo old. */
function consentRaceRow(string $person, string $giver, string $action, int $secondsAgo, ?string $purpose = null): void
{
    DB::table('consent_records')->insert([
        'id' => (string) Str::uuid7(), 'person_id' => $person, 'given_by_user_id' => $giver, 'method' => 'in_app_tick', 'purpose' => $purpose,
        'consent_document_id' => ConsentDocument::query()->where(['key' => 'signup_required', 'locale' => 'bn', 'status' => 'published'])->value('id'),
        'action' => $action, 'context' => 'signup', 'recorded_at' => CarbonImmutable::now()->subSeconds($secondsAgo)->format('Y-m-d H:i:s.uP'),
    ]);
}

/** The work as the manager's own request: what the manager may do has its own tests, no role is seeded here. */
function consentRaceMayAct(Closure $work): Closure
{
    return function () use ($work): void {
        app()->instance(PermissionLookup::class, new class implements PermissionLookup
        {
            public function permissionsFor(User $user): array
            {
                return [AccountPermissions::ACTING_FOR];
            }
        });
        $work();
    };
}

/** One request of this account through the gate; 'ok' when it was let in, else the problem `gate_closed`. */
function consentRaceGate(User $user): Closure
{
    return function () use ($user): void {
        $request = Request::create('/app/account');
        $request->setUserResolver(fn (): User => User::query()->findOrFail($user->id));
        $answer = app(EnsureConsentCurrent::class)->handle($request, fn (): Response => new Response('in'));
        if ($answer->getStatusCode() !== 200) {
            throw new AccountsProblem('gate_closed', 403);
        }
    };
}

/** $work a second later than the other side: the newest consent row is the answer that holds. */
function consentRaceLater(Closure $work): Closure
{
    return function () use ($work): void {
        TestClock::install(CarbonImmutable::now('UTC')->addSecond()->format('Y-m-d H:i:s'));
        $work();
    };
}

/** A committed admin, and version 2 of `signup_required` as a pair of drafts when $drafts. */
function consentRaceAdmin(bool $drafts): User
{
    return consentRaceCommitted(function () use ($drafts): User {
        $admin = User::factory()->kind('staff')->create();
        foreach ($drafts ? ['bn', 'en'] : [] as $locale) {
            DB::table('consent_documents')->insert(['id' => (string) Str::uuid7(), 'key' => 'signup_required', 'audience' => 'patient', 'purposes' => '{terms,privacy,recording,ai_listening}',
                'version' => 2, 'locale' => $locale, 'title' => "New {$locale}", 'body' => "New text {$locale}", 'signup_tick' => 1, 'is_required' => true, 'status' => 'draft']);
        }

        return $admin->refresh();
    });
}

/** The version of the two drafts together, as the page of the admin shows it before the race. */
function consentRaceDraftVersion(): string
{
    return ETag::ofSet('consent_texts', ConsentDocument::query()->where(['key' => 'signup_required', 'version' => 2])->pluck('id')
        ->map(fn (string $id): string => (string) ETag::of('consent_documents', $id))->all());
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
    $publish = fn () => app(PublishConsentText::class)->handle($admin, 'signup_required', 2, consentRaceDraftVersion(), 'Signed off');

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

/*
 * Review of the consent group, M3 (plan-WP-08 decisions 24 and 25): a publish, a withdrawal and an answer at one moment
 * never leave a person past the gate whose consent is not current. The published texts are read inside the transaction
 * under a shared lock, after the person lock; the publisher locks the same rows and waits for nobody else.
 */

it('a new text published while the person answers the old one: the person is asked again, in both orders', function (string $goesFirst, string $isolation): void {
    $admin = consentRaceAdmin(drafts: true);
    [$user, $person] = consentRacePatient();
    $moves = [
        'publish' => fn () => app(PublishConsentText::class)->handle($admin, 'signup_required', 2, consentRaceDraftVersion(), 'Signed off'),
        'answer' => fn () => app(RecordConsentTicks::class)->handle($user, $person->id, ['signup_required' => true], ['signup_required' => 1], 'bn', 'reconsent', null),
    ];
    $before = (int) consentRaceValue($this->a, 'SELECT count(*) FROM consent_records WHERE person_id = ?', [$person->id]);

    $results = consentRaceInTurn($isolation, $moves[$goesFirst], consentRaceLater($moves[$goesFirst === 'publish' ? 'answer' : 'publish']));

    $rows = (int) consentRaceValue($this->a, 'SELECT count(*) FROM consent_records WHERE person_id = ?', [$person->id]);
    // The answer that comes after the publish names a text that is not published any more: refused, and no row.
    expect([$results, $rows - $before])->toBe($goesFirst === 'publish' ? [['ok', 'consent_required'], 0] : [['ok', 'ok'], 1])
        ->and((int) consentRaceValue($this->a, "SELECT version FROM consent_current WHERE person_id = ? AND key = 'signup_required' AND purpose IS NULL", [$person->id]))->toBe(1)
        ->and(consentRaceValue($this->a, 'SELECT consent_check_due FROM users WHERE id = ?', [$user->id]))->toBeTrue();
})->with(['publish', 'answer'])->with(CONSENT_RACE_LEVELS);

it('a new text published while a manager answers the old one for a dependant: refused after it, written before it', function (string $goesFirst, string $isolation): void {
    $admin = consentRaceAdmin(drafts: true);
    [$holder, $own] = consentRacePatient();
    $child = consentRaceChildOf($holder, $own);
    $moves = [
        'publish' => fn () => app(PublishConsentText::class)->handle($admin, 'signup_required', 2, consentRaceDraftVersion(), 'Signed off'),
        'answer' => consentRaceMayAct(fn () => app(RenewConsent::class)->handle($holder, $child->id, ['signup_required' => true], ['signup_required' => 1], 'bn')),
    ];

    $results = consentRaceInTurn($isolation, $moves[$goesFirst], consentRaceLater($moves[$goesFirst === 'publish' ? 'answer' : 'publish']));

    expect($results)->toBe($goesFirst === 'publish' ? ['ok', 'consent_text_changed'] : ['ok', 'ok'])
        ->and((int) consentRaceValue($this->a, 'SELECT count(*) FROM consent_records WHERE person_id = ?', [$child->id]))->toBe($goesFirst === 'publish' ? 1 : 2);
})->with(['publish', 'answer'])->with(CONSENT_RACE_LEVELS);

it('a withdrawal of the required tick while another request of the person clears the flag: the gate stands', function (string $goesFirst, string $isolation): void {
    [$user, $person] = consentRacePatient();
    // Flagged although current: the next request clears it (decision 25).
    consentRaceCommitted(fn () => DB::table('users')->where('id', $user->id)->update(['consent_check_due' => true]));
    $moves = [
        'withdraw' => fn () => app(WithdrawConsent::class)->handle($user, $person->id, 'signup_required'),
        'request' => consentRaceGate($user),
    ];

    $results = consentRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'withdraw' ? 'request' : 'withdraw']);

    expect($results)->toBe($goesFirst === 'withdraw' ? ['ok', 'gate_closed'] : ['ok', 'ok'])
        ->and(consentRaceValue($this->a, "SELECT action FROM consent_current WHERE person_id = ? AND key = 'signup_required' AND purpose IS NULL", [$person->id]))->toBe('withdrawn')
        ->and(consentRaceValue($this->a, 'SELECT consent_check_due FROM users WHERE id = ?', [$user->id]))->toBeTrue();
})->with(['withdraw', 'request'])->with(CONSENT_RACE_LEVELS);

it('a new text published while a request of the person clears the flag: the gate stands', function (string $goesFirst, string $isolation): void {
    $admin = consentRaceAdmin(drafts: true);
    [$user] = consentRacePatient();
    consentRaceCommitted(fn () => DB::table('users')->where('id', $user->id)->update(['consent_check_due' => true]));
    $moves = [
        'publish' => fn () => app(PublishConsentText::class)->handle($admin, 'signup_required', 2, consentRaceDraftVersion(), 'Signed off'),
        'request' => consentRaceGate($user),
    ];

    $results = consentRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'publish' ? 'request' : 'publish']);

    expect($results)->toBe($goesFirst === 'publish' ? ['ok', 'gate_closed'] : ['ok', 'ok'])
        ->and(consentRaceValue($this->a, 'SELECT consent_check_due FROM users WHERE id = ?', [$user->id]))->toBeTrue();
})->with(['publish', 'request'])->with(CONSENT_RACE_LEVELS);

it('two admins saving the same draft from pages opened together: the first stands, the second is told it is stale', function (string $isolation): void {
    consentRaceAdmin(drafts: true);
    $id = (string) consentRaceValue($this->a, "SELECT id FROM consent_documents WHERE key = 'signup_required' AND version = 2 AND locale = 'en'", []);
    $version = (string) ETag::of('consent_documents', $id);
    $save = fn (string $words): Closure => fn () => app(UpdateConsentDraft::class)
        ->handle($id, ['terms', 'privacy', 'recording', 'ai_listening'], "Title {$words}", $words, 'The lawyer sent it', $version);

    $results = consentRaceInTurn($isolation, $save('first'), $save('second'));

    expect($results)->toBe(['ok', 'stale_write'])
        ->and(consentRaceValue($this->a, 'SELECT body FROM consent_documents WHERE id = ?', [$id]))->toBe('first');
})->with(CONSENT_RACE_LEVELS);

/*
 * The person lock of two Actions that no test saw (review of the consent group, guards 4 and 5), on a dependant: no login
 * row stands behind a dependant, so nothing else keeps the two sides apart.
 */

it('withdrawing the required tick of a dependant against giving it again: the consent and the deletion request agree', function (string $goesFirst, string $isolation): void {
    [$holder, $own] = consentRacePatient();
    $child = consentRaceChildOf($holder, $own);
    $moves = [
        'withdraw' => consentRaceMayAct(fn () => app(WithdrawConsent::class)->handle($holder, $child->id, 'signup_required')),
        'renew' => consentRaceMayAct(fn () => app(RenewConsent::class)->handle($holder, $child->id, ['signup_required' => true], ['signup_required' => 1], 'bn')),
    ];
    $goesSecond = $goesFirst === 'withdraw' ? 'renew' : 'withdraw';

    $results = consentRaceInTurn($isolation, $moves[$goesFirst], consentRaceLater($moves[$goesSecond]));

    $state = consentRaceValue($this->a, "SELECT action FROM consent_current WHERE person_id = ? AND key = 'signup_required' AND purpose IS NULL", [$child->id]);
    $open = (int) consentRaceValue($this->a, "SELECT count(*) FROM data_rights_requests WHERE person_id = ? AND type = 'deletion' AND status = 'received'", [$child->id]);
    expect([$results, $state, $open])->toBe([['ok', 'ok'], ...($goesSecond === 'renew' ? ['given', 0] : ['withdrawn', 1])]);
})->with(['withdraw', 'renew'])->with(CONSENT_RACE_LEVELS);

it('AI listening turned on while the required tick is withdrawn: no yes to one purpose of a text that is withdrawn', function (string $goesFirst, string $isolation): void {
    [$holder, $own] = consentRacePatient();
    $child = consentRaceChildOf($holder, $own);
    consentRaceCommitted(fn () => consentRaceRow($child->id, $holder->id, 'withdrawn', 30, 'ai_listening'));
    $moves = [
        'withdraw' => consentRaceMayAct(fn () => app(WithdrawConsent::class)->handle($holder, $child->id, 'signup_required')),
        'turn on' => consentRaceMayAct(fn () => app(SetAiListening::class)->handle($holder, $child->id, true)),
    ];
    $goesSecond = $goesFirst === 'withdraw' ? 'turn on' : 'withdraw';

    $results = consentRaceInTurn($isolation, $moves[$goesFirst], consentRaceLater($moves[$goesSecond]));

    $yes = (int) consentRaceValue($this->a, "SELECT count(*) FROM consent_records WHERE person_id = ? AND purpose = 'ai_listening' AND action = 'given'", [$child->id]);
    expect([$results, $yes])->toBe($goesSecond === 'turn on' ? [['ok', 'consent_required_for_person'], 0] : [['ok', 'ok'], 1])
        ->and(consentRaceValue($this->a, "SELECT action FROM consent_current WHERE person_id = ? AND key = 'signup_required' AND purpose IS NULL", [$child->id]))->toBe('withdrawn');
})->with(['withdraw', 'turn on'])->with(CONSENT_RACE_LEVELS);
