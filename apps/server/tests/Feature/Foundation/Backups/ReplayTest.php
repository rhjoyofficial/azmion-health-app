<?php

declare(strict_types=1);

use App\Core\Audit\AuditLogger;
use App\Core\Database\Partitions;
use App\Core\DataRights\ErasesAgain;
use App\Core\DataRights\HealthRecord\HealthRecordRule;
use App\Core\DataRights\HealthRecord\HealthRecordYears;
use App\Core\DataRights\Retention\RetentionNight;
use App\Core\Notify\Models\MessageLog;
use App\Models\User;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\Accounts\Support\Erasure\ErasureLog;
use App\Modules\Accounts\Support\Moves\MergedProfile;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Backups\OutsideLog;
use App\Modules\Foundation\Backups\RestoreDoor;
use App\Modules\Foundation\Jobs\ShipDeletionLogJob;
use App\Modules\Foundation\Models\BackupRun;
use App\Modules\Foundation\Models\DeletionLog;
use App\Modules\Foundation\Models\ServiceCheck;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplicationErasureFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\SignUpFixtures;

/*
 * A restore must not bring back who was deleted (plan-WP-25 decision 14, B3). The restore itself is played here: the log outside gets files this
 * database has never written, as if it stood at the evening before. The real way, with two databases, is infra/local/backup/try.sh.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    config(['core.backup.outside_disk' => 'outside', 'app.maintenance.driver' => 'array']);
    $this->disk = Storage::fake('outside');
    DeletionFixtures::everythingIsBuilt();
    ErasureFixtures::templates();
    app()->call([new ShipDeletionLogJob, 'handle']);
});

/** @return array<string, mixed> a line as the lost database wrote it */
function w25p_line(string $type, string $id, string $method = 'deleted', ?string $person = null, ?string $rule = null, ?string $run = null): array
{
    return ['id' => (string) Str::uuid7(), 'type' => $type, 'record' => $id, 'person' => $person, 'method' => $method, 'trigger' => $method === 'tombstoned' ? 'data_rights' : 'retention',
        'rule' => $rule ?? ($method === 'tombstoned' ? ErasureLog::RULE : 'retention.x'), 'value' => '1', 'files' => 0, 'run' => $run ?? (string) Str::uuid7(), 'at' => '2027-01-15T05:00:00.000000Z'];
}

/** @param  list<array<string, mixed>>  $lines */
function w25p_outside(array $lines, string $until = '2027-01-15 07:00:00+00'): void
{
    $last = DB::table('deletion_shipments')->orderByDesc('number')->first();
    $files = Storage::disk('outside')->files('deletion-log');
    $previous = app(OutsideLog::class)->read(count($files))['sha256'];
    app(OutsideLog::class)->write(count($files) + 1, CarbonImmutable::parse($until), $previous, $lines);
    expect($last)->not->toBeNull();
}

/** @param  array<string, mixed>  $with */
function w25p_replay(array $with = []): int
{
    app()->maintenanceMode()->activate([]);
    // The jobs in it are commands too, and Artisan::output() is that of the last one.
    test()->said = new BufferedOutput;

    return Artisan::call('restore:replay', ['--stopped-at' => '2027-01-15T12:30+06:00', ...$with], test()->said);
}

/** @return array<string, mixed> what the last replay wrote in the book */
function w25p_proof(): array
{
    return BackupRun::query()->where('kind', 'restore_replay')->orderByDesc('id')->firstOrFail()->proof ?? [];
}

/** @return array<string, string> an admin who takes the rest on themselves */
function w25p_admin(): array
{
    AccessFixtures::staff(['ADM'])->forceFill(['email' => 'admin@example.test'])->save();

    return ['--by' => 'admin@example.test', '--reason' => 'I looked at each of them'];
}

function w25p_said(): string
{
    return test()->said->fetch();
}

function w25p_isOpen(): bool
{
    return ! app()->isDownForMaintenance();
}

it('erases again who was erased after the copy, sends nobody a text, and opens', function (): void {
    $user = User::factory()->withPhone()->create();
    $person = Person::factory()->create(['user_id' => $user->id]);
    DeletionFixtures::off($person);
    $this->clock->advance('30 days');
    app(Partitions::class)->ensureAll();
    $texts = MessageLog::query()->count();
    w25p_outside([$line = w25p_line('persons', $person->id, 'tombstoned', $person->id)], '2027-02-14 07:00:00+00');

    expect(w25p_replay(['--stopped-at' => '2027-02-14T12:30+06:00']))->toBe(0, w25p_said())->and(w25p_isOpen())->toBeTrue()
        ->and($person->refresh()->erased_at)->not->toBeNull()->and($user->refresh()->only(['status', 'phone_enc']))->toBe(['status' => 'erased', 'phone_enc' => null])
        ->and(MessageLog::query()->count())->toBe($texts)
        ->and(DB::table('data_rights_requests')->where('person_id', $person->id)->value('status'))->toBe('cancelled')
        ->and(DB::table('deletion_logs')->where('id', $line['id'])->exists())->toBeTrue()
        ->and(BackupRun::query()->where('kind', 'restore_replay')->sole()->only(['status', 'proof']))->toMatchArray(['status' => 'ok']);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    // The list outside goes on where it was.
    app()->call([new ShipDeletionLogJob, 'handle']);
    expect(DB::table('deletion_shipments')->orderBy('number')->pluck('number')->all())->toBe([1, 2, 3]);
});

it('erases also when the copy is so old that nobody had asked for it yet', function (): void {
    $user = User::factory()->withPhone()->create();
    $person = Person::factory()->create(['user_id' => $user->id]);
    w25p_outside([w25p_line('persons', $person->id, 'tombstoned', $person->id), w25p_line('persons', (string) Str::uuid7(), 'tombstoned')]);

    expect(w25p_replay())->toBe(0, w25p_said())->and($person->refresh()->erased_at)->not->toBeNull();
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
});

it('asks for the legal hold again: that person stays, and the door stays shut until an admin says why it may open', function (): void {
    $user = User::factory()->withPhone()->create();
    $person = Person::factory()->create(['user_id' => $user->id]);
    LegalHold::factory()->create(['person_id' => $person->id]);
    w25p_outside([w25p_line('persons', $person->id, 'tombstoned', $person->id)]);

    expect(w25p_replay())->toBe(1)->and(w25p_said())->toContain($person->id)->and(w25p_isOpen())->toBeFalse()->and($person->refresh()->erased_at)->toBeNull()
        ->and(BackupRun::query()->where('kind', 'restore_replay')->sole()->only(['status', 'error']))->toBe(['status' => 'failed', 'error' => 'still_shut']);

    $admin = AccessFixtures::staff(['ADM']);
    $admin->forceFill(['email' => 'admin@example.test'])->save();
    expect(w25p_replay(['--by' => 'admin@example.test', '--reason' => 'short']))->toBe(2)
        ->and(w25p_replay(['--by' => 'nobody@example.test', '--reason' => 'The hold is asked about today']))->toBe(2)->and(w25p_isOpen())->toBeFalse()
        ->and(w25p_replay(['--by' => 'admin@example.test', '--reason' => 'The hold is asked about today']))->toBe(0, w25p_said())->and(w25p_isOpen())->toBeTrue()
        ->and(DB::table('audit_logs')->where('action', 'restore.replayed')->where('reason', 'The hold is asked about today')->count())->toBe(1);
});

it('takes old rows again, and names what is still there', function (): void {
    // The first night of a rule only counts, and a database from a copy has had many nights.
    app(RetentionNight::class)->run();
    $this->clock->advance('13 hours');
    $old = ServiceCheck::factory()->create(['checked_at' => '2026-06-01 10:00+00']);
    $young = ServiceCheck::factory()->create(['checked_at' => '2027-01-15 05:00+00']);
    w25p_outside([w25p_line('service_checks', $old->id)]);
    expect(w25p_replay())->toBe(0, w25p_said())->and(ServiceCheck::query()->pluck('id')->all())->toBe([$young->id]);

    w25p_outside([w25p_line('service_checks', $young->id), w25p_line('no_such_table', (string) Str::uuid7())]);
    expect(w25p_replay())->toBe(1)->and(w25p_said())->toContain('"service_checks": 1')->and(w25p_isOpen())->toBeFalse();
});

/** Somebody whose health record is years over, with one entry left in it. */
function w25p_oldRecord(): PersonAllergy
{
    $person = Person::factory()->create(['birth_date' => '1980-01-01', 'created_at' => '2015-01-01 00:00:00+00']);

    return PersonAllergy::factory()->create(['person_id' => $person->id, 'created_at' => '2015-01-02 00:00:00+00']);
}

it('ends health records again that ended after the copy, and no brake keeps it from that', function (int $more, int $exit, int $left): void {
    $old = [w25p_oldRecord(), w25p_oldRecord()];
    for ($one = 0; $one < $more; $one++) {
        w25p_oldRecord();
    }
    app(RetentionNight::class)->run(HealthRecordRule::KEY, countOnly: true);
    $this->clock->advance('24 hours');
    SignUpFixtures::setting('retention.brake_least_rows', 1);
    SignUpFixtures::setting('retention.brake_rows', 1);
    w25p_outside(array_map(fn (PersonAllergy $entry): array => w25p_line('person_allergies', $entry->id, 'deleted', $entry->person_id, HealthRecordYears::RULE), $old), '2027-01-16 07:00:00+00');

    expect(w25p_replay(['--stopped-at' => '2027-01-16T12:30+06:00']))->toBe($exit, w25p_said())->and(PersonAllergy::query()->count())->toBe($left)->and(w25p_isOpen())->toBe($exit === 0);
})->with([
    'those the log names, and nobody else' => [0, 0, 0],
    // One more is due than the log knows: that is no replay any more, and the brake asks for a person to look.
    'one more than the log names' => [1, 1, 3],
]);

it('stays shut, and touches nothing, when a file of the log is missing', function (): void {
    $user = User::factory()->withPhone()->create();
    $person = Person::factory()->create(['user_id' => $user->id]);
    w25p_outside([]);
    w25p_outside([w25p_line('persons', $person->id, 'tombstoned', $person->id)]);
    $this->disk->delete('deletion-log/0000000002.jsonl');
    $admin = AccessFixtures::staff(['ADM']);
    $admin->forceFill(['email' => 'admin@example.test'])->save();

    expect(w25p_replay(['--by' => 'admin@example.test', '--reason' => 'I want it open at once']))->toBe(1)->and(w25p_said())->toContain('number 2')
        ->and(w25p_isOpen())->toBeFalse()->and($person->refresh()->erased_at)->toBeNull();
});

it('stays shut when nobody can know what was deleted in the last minutes', function (): void {
    w25p_outside([], '2027-01-15 06:10:00+00');

    expect(w25p_replay())->toBe(1)->and(w25p_said())->toContain('"unknown_from": "2027-01-15T06:10:00Z"')->and(w25p_isOpen())->toBeFalse()
        ->and(w25p_replay(['--stopped-at' => '2027-01-15T12:05+06:00']))->toBe(0);
});

it('signs everybody out', function (): void {
    $user = User::factory()->withPhone()->create();
    DB::table('device_sessions')->insert(['user_id' => $user->id, 'app' => 'web', 'platform' => 'web', 'last_seen_at' => $this->clock->now()]);
    w25p_outside([]);
    w25p_replay();

    expect(DB::table('device_sessions')->whereNull('revoked_at')->count())->toBe(0);
});

it('does nothing while the app is open', function (): void {
    expect(Artisan::call('restore:replay', ['--stopped-at' => '2027-01-15T12:30+06:00']))->toBe(2)->and(BackupRun::query()->count())->toBe(0);
});

it('shuts the app by itself when the database is behind the log, and only then', function (): void {
    expect(Artisan::call('restore:door'))->toBe(0)->and(w25p_isOpen())->toBeTrue();
    // A run that broke between its file and its row: the lines are all here.
    $known = DeletionLog::factory()->create();
    w25p_outside([[...w25p_line('vault_items', $known->record_id), 'id' => $known->id]]);
    expect(Artisan::call('restore:door'))->toBe(0)->and(w25p_isOpen())->toBeTrue();

    w25p_outside([]);
    expect(app(RestoreDoor::class)->look()->isShut())->toBeTrue()->and(Artisan::call('restore:door'))->toBe(1)->and(w25p_isOpen())->toBeFalse();
});

it('shuts for one deletion that is unknown here, and sends nothing out before the replay', function (): void {
    w25p_outside([w25p_line('vault_items', (string) Str::uuid7())]);

    expect(Artisan::call('restore:door'))->toBe(1)->and(w25p_isOpen())->toBeFalse()
        ->and(fn () => app()->call([new ShipDeletionLogJob, 'handle']))->toThrow(RuntimeException::class, 'restore:replay');
});

it('stays shut the second time too: what the first replay wrote is no sign of the lost system', function (): void {
    w25p_outside([], '2027-01-15 06:10:00+00');
    // The running system wrote this last, and it is in the copy.
    $this->clock->set('2027-01-15 06:20:00');
    app(AuditLogger::class)->audit('setting.changed', User::factory()->create());

    $this->clock->set('2027-01-15 08:00:00');
    expect(w25p_replay())->toBe(1);
    $first = w25p_proof();
    $this->clock->set('2027-01-15 09:00:00');
    expect(w25p_replay())->toBe(1)->and(w25p_isOpen())->toBeFalse()
        // Also with a time that is later than all of ours.
        ->and(w25p_replay(['--stopped-at' => '2027-01-15T14:45+06:00']))->toBe(1)->and(w25p_isOpen())->toBeFalse()
        ->and($first['copy_until'])->toBe('2027-01-15T06:20:00Z')->and(w25p_proof()['copy_until'])->toBe($first['copy_until'])
        ->and(w25p_replay(w25p_admin()))->toBe(0);
});

it('stays shut when a job wrote into the audit trail before the first replay', function (): void {
    w25p_outside([], '2027-01-15 06:10:00+00');
    $this->clock->set('2027-01-15 07:59:00');
    app(AuditLogger::class)->audit('setting.changed', User::factory()->create());

    expect(w25p_replay())->toBe(1)->and(w25p_proof()['unknown_from'])->toBe('2027-01-15T06:10:00Z')->and(w25p_isOpen())->toBeFalse();
});

it('never erases a profile that only moved, nor one by a rule it does not know: these are done by hand', function (string $rule): void {
    $user = User::factory()->withPhone()->create();
    $person = Person::factory()->create(['user_id' => $user->id]);
    w25p_outside([w25p_line('persons', $person->id, 'tombstoned', $person->id, $rule)]);

    expect(w25p_replay())->toBe(1)->and(w25p_proof())->toMatchArray(['erased' => 0, 'failed' => [], 'by_hand' => ["persons {$person->id}: {$rule}"]])
        ->and($person->refresh()->erased_at)->toBeNull()->and($user->refresh()->status)->toBe('active')->and(w25p_isOpen())->toBeFalse()
        ->and(w25p_replay(w25p_admin()))->toBe(0)->and($person->refresh()->erased_at)->toBeNull()->and($user->refresh()->phone_hash)->not->toBeNull();
})->with([MergedProfile::RULE, 'some.rule_of_tomorrow']);

it('erases again an application of a doctor, and its login', function (): void {
    ['doctor' => $doctor] = ApplicationErasureFixtures::everywhere();
    $run = (string) Str::uuid7();
    w25p_outside([w25p_line('doctors', $doctor->id, 'tombstoned', rule: 'doctors.application.withdrawn', run: $run), w25p_line('users', $doctor->user_id, 'tombstoned', rule: 'doctors.application.withdrawn', run: $run)]);

    expect(w25p_replay())->toBe(0, w25p_said())->and(w25p_proof()['erased'])->toBe(1)->and(ApplicationErasureFixtures::isErased($doctor))->toBeTrue()
        ->and(User::query()->findOrFail($doctor->user_id)->status)->toBe('erased')->and(w25p_isOpen())->toBeTrue();
});

it('empties a login again whose application came after the copy', function (): void {
    $user = User::factory()->withPhone()->create();
    w25p_outside([w25p_line('doctors', (string) Str::uuid7(), 'tombstoned', rule: 'doctors.application.withdrawn'), w25p_line('users', $user->id, 'tombstoned', rule: 'doctors.application.withdrawn')]);

    expect(w25p_replay())->toBe(0, w25p_said())->and($user->refresh()->status)->toBe('erased')->and($user->phone_hash)->toBeNull();
});

it('leaves an application under a legal hold, with its login, for an admin to decide', function (): void {
    ['doctor' => $doctor] = ApplicationErasureFixtures::everywhere();
    $patient = ApplicationErasureFixtures::patientWithTheNumberOf($doctor->user);
    LegalHold::factory()->create(['person_id' => Person::query()->where('user_id', $patient->id)->value('id'), 'consult_id' => null, 'released_at' => null]);
    $run = (string) Str::uuid7();
    w25p_outside([w25p_line('doctors', $doctor->id, 'tombstoned', rule: 'doctors.application.withdrawn', run: $run), w25p_line('users', $doctor->user_id, 'tombstoned', rule: 'doctors.application.withdrawn', run: $run)]);

    expect(w25p_replay())->toBe(1)->and(w25p_proof())->toMatchArray(['held' => ["doctors {$doctor->id}"], 'failed' => []])
        ->and(ApplicationErasureFixtures::isErased($doctor))->toBeFalse()->and(User::query()->findOrFail($doctor->user_id)->status)->not->toBe('erased')
        ->and(w25p_replay(w25p_admin()))->toBe(0);
});

it('empties no login whose number belongs to somebody under a legal hold', function (): void {
    $login = ApplicationErasureFixtures::application('draft')->user;
    $patient = ApplicationErasureFixtures::patientWithTheNumberOf($login);
    LegalHold::factory()->create(['person_id' => Person::query()->where('user_id', $patient->id)->value('id'), 'consult_id' => null, 'released_at' => null]);
    // The application itself came after the copy, or was never one: only the login is told.
    w25p_outside([w25p_line('users', $login->id, 'tombstoned', rule: 'doctors.application.withdrawn')]);

    expect(w25p_replay())->toBe(1)->and(w25p_proof()['held'])->toBe(["users {$login->id}"])->and($login->refresh()->phone_hash)->not->toBeNull();
});

it('empties the login of a former member of staff again, its name too, and opens', function (): void {
    $login = AccessFixtures::staff(['OPS'], 'Rahima Khatun');
    DB::table('user_roles')->where('user_id', $login->id)->update(['revoked_at' => '2020-01-01 00:00:00+00']);
    $line = fn (string $type, string $method): array => w25p_line($type, $login->id, $method, rule: 'retention.operations.years', run: '019b1000-0000-7000-8000-0000000000aa');
    w25p_outside([$line('staff_profiles', 'anonymised'), $line('users', 'tombstoned')]);

    expect(w25p_replay())->toBe(0, w25p_said())->and($login->refresh()->only(['status', 'phone_enc']))->toBe(['status' => 'erased', 'phone_enc' => null])
        ->and(DB::table('staff_profiles')->where('user_id', $login->id)->value('display_name'))->toBe('Former member of staff');
});

it('keeps the login of a former member of staff whose number is under a legal hold, with its name, and says only that', function (): void {
    $login = AccessFixtures::staff(['OPS'], 'Rahima Khatun');
    DB::table('user_roles')->where('user_id', $login->id)->update(['revoked_at' => '2020-01-01 00:00:00+00']);
    $patient = ApplicationErasureFixtures::patientWithTheNumberOf($login);
    LegalHold::factory()->create(['person_id' => Person::query()->where('user_id', $patient->id)->value('id'), 'consult_id' => null, 'released_at' => null]);
    $line = fn (string $type, string $method): array => w25p_line($type, $login->id, $method, rule: 'retention.operations.years', run: '019b1000-0000-7000-8000-0000000000aa');
    w25p_outside([$line('staff_profiles', 'anonymised'), $line('users', 'tombstoned')]);

    expect(w25p_replay())->toBe(1)->and(w25p_proof())->toMatchArray(['held' => ["users {$login->id}"], 'failed' => [], 'emptied' => []])
        ->and(DB::table('staff_profiles')->where('user_id', $login->id)->value('display_name'))->toBe('Rahima Khatun');
});

it('lets nobody wave through somebody who was erased and still stands here', function (): void {
    // In the copy this one is a doctor who works: nothing of ours erases that.
    $doctor = Doctor::factory()->create(['status' => 'approved']);
    w25p_outside([w25p_line('doctors', $doctor->id, 'tombstoned', rule: 'doctors.application.withdrawn')]);

    expect(w25p_replay(w25p_admin()))->toBe(1)->and(w25p_proof()['failed'])->toBe(["doctors {$doctor->id}"])->and(w25p_isOpen())->toBeFalse();
});

it('knows every kind of record that the code buries, so none is forgotten', function (): void {
    $root = dirname(__DIR__, 4).'/app/';
    $tables = DB::table('information_schema.tables')->where('table_schema', 'public')->pluck('table_name')->all();
    $kinds = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = str_replace('\\', '/', (string) $file);
        if (! str_ends_with($path, '.php') || str_contains($path, 'Foundation/Backups/')) {
            continue;
        }
        foreach (file($path) as $at => $line) {
            if (! str_contains($line, "'tombstoned'") || preg_match('#^\s*(\*|//|/\*)#', $line) === 1) {
                continue;
            }
            preg_match_all("/'([a-z_]+)'/", $line, $words);
            $named = array_values(array_intersect($words[1], $tables));
            expect($named)->toHaveCount(1, "{$path}:{$at} buries a record, and no table stands on that line");
            $kinds[] = $named[0];
        }
    }
    sort($kinds);
    $known = ['users', ...array_map(static fn (ErasesAgain $again): string => $again->type(), iterator_to_array(app()->tagged(ErasesAgain::TAG), false))];
    sort($known);

    expect(array_values(array_unique($kinds)))->toBe($known)->toBe(['doctors', 'persons', 'users']);
});

it('names what was emptied and came back, and leaves it out of the log until somebody does it', function (): void {
    $doctor = Doctor::factory()->create(['status' => 'approved', 'contact_phone' => '+8801700000123']);
    $line = w25p_line('doctors', $doctor->id, 'anonymised', rule: 'doctors.doctor.left');
    w25p_outside([$line, w25p_line('doctors', (string) Str::uuid7(), 'anonymised', rule: 'doctors.doctor.left')]);

    expect(w25p_replay())->toBe(1)->and(w25p_proof()['emptied'])->toBe(['doctors' => 1])->and(w25p_isOpen())->toBeFalse()
        ->and(w25p_replay(w25p_admin()))->toBe(0)
        // LeftDoctorData asks the log whether this doctor is done: a line for what still stands here would keep it for ever.
        ->and(DeletionLog::query()->whereKey($line['id'])->exists())->toBeFalse();
});

it('finds done what a job of the night emptied again', function (): void {
    $doctor = Doctor::factory()->create(['status' => 'left', 'contact_phone' => '+8801700000123', 'bio_en' => 'I treat children.']);
    w25p_outside([w25p_line('doctors', $doctor->id, 'anonymised', rule: 'doctors.doctor.left')]);

    expect(w25p_replay())->toBe(0, w25p_said())->and($doctor->refresh()->contact_phone)->toBeNull();
});
