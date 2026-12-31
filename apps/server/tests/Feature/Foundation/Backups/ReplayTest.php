<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use App\Core\DataRights\Retention\RetentionNight;
use App\Core\Notify\Models\MessageLog;
use App\Models\User;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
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
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;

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
function w25p_line(string $type, string $id, string $method = 'deleted', ?string $person = null): array
{
    return ['id' => (string) Str::uuid7(), 'type' => $type, 'record' => $id, 'person' => $person, 'method' => $method, 'trigger' => $method === 'tombstoned' ? 'data_rights' : 'retention',
        'rule' => 'retention.x', 'value' => '1', 'files' => 0, 'run' => (string) Str::uuid7(), 'at' => '2027-01-15T05:00:00.000000Z'];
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
    expect(app(RestoreDoor::class)->isShut())->toBeTrue()->and(Artisan::call('restore:door'))->toBe(1)->and(w25p_isOpen())->toBeFalse();
});

it('shuts for one deletion that is unknown here, and sends nothing out before the replay', function (): void {
    w25p_outside([w25p_line('vault_items', (string) Str::uuid7())]);

    expect(Artisan::call('restore:door'))->toBe(1)->and(w25p_isOpen())->toBeFalse()
        ->and(fn () => app()->call([new ShipDeletionLogJob, 'handle']))->toThrow(RuntimeException::class, 'restore:replay');
});
