<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Modules\Accounts\Jobs\RunDueDeletionsJob;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\Erasure\ErasureLog;
use App\Modules\Accounts\Support\SwitchedOff;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Backups\OutsideLog;
use App\Modules\Foundation\Jobs\ShipDeletionLogJob;
use App\Modules\Foundation\Models\BackupRun;
use App\Modules\Services\Models\ServiceOrder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplicationErasureFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\LocalBuckets;
use Tests\Support\PeopleFixtures;
use Tests\Support\ServiceFixtures as Svc;

/*
 * Somebody was erased after the copy, and in the copy something of theirs is still open: an order that runs, money on its way. Nobody can close it
 * while the app is shut, and one patient must not keep a clinic shut. So they go back to where they stood before the erasure: switched off, seen by
 * nobody. The ordinary run erases them when it has ended (plan-WP-25 decision 14).
 */

beforeEach(function (): void {
    $this->clock = Svc::boot();
    config(['core.backup.outside_disk' => 'outside', 'app.maintenance.driver' => 'array']);
    LocalBuckets::use();
    Storage::fake('outside');
    DeletionFixtures::everythingIsBuilt();
    ErasureFixtures::templates();
    app()->call([new ShipDeletionLogJob, 'handle']);
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->order = Svc::unpaid($this->user, $this->person->id, 1000, Svc::lab());
    Svc::paid($this->user, $this->order->id, 1000);
    $this->admin = AccessFixtures::staff(['ADM']);
    $this->admin->forceFill(['email' => 'admin@example.test'])->save();
});

/** @param  list<array<string, mixed>>  $more  lines of the same erasure */
function w25q_lost(Person $person, array $more = []): void
{
    $run = (string) Str::uuid7();
    $line = static fn (array $with): array => [...['id' => (string) Str::uuid7(), 'person' => $person->id, 'trigger' => 'data_rights', 'rule' => ErasureLog::RULE, 'value' => '1', 'files' => 0,
        'run' => $run, 'at' => '2027-01-15T05:00:00.000000Z', 'method' => 'tombstoned'], ...$with];
    $lines = [$line(['type' => 'persons', 'record' => $person->id]), $line(['type' => 'users', 'record' => $person->user_id])];
    app(OutsideLog::class)->write(2, test()->clock->now()->addDay(), app(OutsideLog::class)->read(1)['sha256'], [...$lines, ...array_map($line, $more)]);
}

function w25q_replay(bool $confirmed = false): int
{
    app()->maintenanceMode()->activate([]);
    app()->forgetScopedInstances();
    $code = Artisan::call('restore:replay', ['--stopped-at' => test()->clock->now()->format('Y-m-d\TH:iP'), ...($confirmed ? ['--by' => 'admin@example.test', '--reason' => 'Their order still runs'] : [])]);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');

    return $code;
}

/** @return array<string, mixed> */
function w25q_proof(): array
{
    return BackupRun::query()->where('kind', 'restore_replay')->orderByDesc('id')->firstOrFail()->proof ?? [];
}

function w25q_isSeen(Person $person): bool
{
    return Person::open()->whereKey($person->id)->exists();
}

function w25q_close(ServiceOrder $order): void
{
    $order->refresh()->forceFill(['status' => 'accepted'])->save();
    $order->forceFill(['status' => 'in_progress'])->save();
    $order->forceFill(['status' => 'completed', 'contact_hidden_at' => Svc::now()])->save();
}

function w25q_file(Person $owner): StoredFile
{
    $stream = fopen('php://temp', 'r+b');
    fwrite($stream, 'sugar 8.1');
    rewind($stream);

    return app(FileStore::class)->storeGenerated(ObjectPath::vault($owner->id), $stream, 'application/pdf', ownerPersonId: $owner->id);
}

/** The hourly run, as the worker does it. */
function w25q_hourly(): void
{
    app()->forgetScopedInstances();
    app()->call([new RunDueDeletionsJob, 'handle']);
}

it('leaves somebody switched off who was so in the copy, and the ordinary run erases them after their order', function (): void {
    $request = ErasureFixtures::due($this->clock, $this->person);
    w25q_lost($this->person);

    expect(w25q_replay())->toBe(1)->and(w25q_proof())->toMatchArray(['erased' => 0, 'failed' => [], 'waiting' => ["persons {$this->person->id}: live_order"], 'left' => [], 'emptied' => []])
        ->and(app()->isDownForMaintenance())->toBeTrue()
        ->and(w25q_replay(confirmed: true))->toBe(0)->and(app()->isDownForMaintenance())->toBeFalse()
        ->and(app(SwitchedOff::class)->isOff($this->person->id))->toBeTrue()->and(w25q_isSeen($this->person))->toBeFalse()->and($this->user->refresh()->status)->toBe('closed')
        ->and($request->refresh()->accepted_by)->not->toBe($this->admin->id);

    w25q_close($this->order);
    w25q_hourly();
    expect($this->person->refresh()->erased_at)->not->toBeNull()->and($this->user->refresh()->status)->toBe('erased')->and($request->refresh()->status)->toBe('done');
});

it('switches somebody off again who was not yet in the copy, when an admin opens', function (?string $status): void {
    $app = PeopleFixtures::app($this->user);
    if ($status !== null) {
        DeletionFixtures::asked($this->person, $this->user, ['status' => $status]);
    }
    w25q_lost($this->person);

    expect(w25q_replay())->toBe(1)->and(w25q_proof()['waiting'])->toBe(["persons {$this->person->id}: live_order"])
        ->and(w25q_replay(confirmed: true))->toBe(0)->and(w25q_isSeen($this->person))->toBeFalse()->and($this->user->refresh()->status)->toBe('closed');
    PeopleFixtures::api('get', '/api/v1/me/data-requests', [], $app)->assertUnauthorized();
    $request = DataRightsRequest::query()->where('person_id', $this->person->id)->sole();
    // The database gives everybody who is switched off fourteen days, and asks who said yes.
    expect($request->only(['status', 'accepted_by']))->toBe(['status' => 'switched_off', 'accepted_by' => $this->admin->id])
        ->and($request->erase_after?->greaterThan($this->clock->now()->addDays(14)))->toBeTrue();

    w25q_close($this->order);
    $request->forceFill(['last_notice_at' => $this->clock->now(), 'last_notice_to' => [$this->user->id]])->save();
    $this->clock->set($request->erase_after->addHour());
    app(Partitions::class)->ensureAll();
    w25q_hourly();
    expect($this->person->refresh()->erased_at)->not->toBeNull();
})->with(['nobody had asked' => [null], 'received' => ['received'], 'in progress' => ['in_progress'], 'waiting for the patient' => ['waiting_patient']]);

it('takes no file of somebody who waits, or who is held', function (bool $isHeld): void {
    ErasureFixtures::due($this->clock, $this->person);
    if ($isHeld) {
        LegalHold::factory()->create(['person_id' => $this->person->id, 'consult_id' => null, 'released_at' => null]);
    }
    $file = w25q_file($this->person);
    w25q_lost($this->person, [['type' => 'files', 'record' => $file->id, 'method' => 'deleted']]);

    expect(w25q_replay())->toBe(1)->and(w25q_proof()[$isHeld ? 'held' : 'waiting'])->toHaveCount(1)->and($file->refresh()->deleted_at)->toBeNull();
})->with(['who waits' => [false], 'who is held' => [true]]);

it('asks for the hold before a file goes that a job had taken', function (): void {
    LegalHold::factory()->create(['person_id' => $this->person->id, 'consult_id' => null, 'released_at' => null]);
    [$held, $free] = [w25q_file($this->person), w25q_file(Person::factory()->create())];
    $line = static fn (StoredFile $file): array => ['id' => (string) Str::uuid7(), 'type' => 'files', 'record' => $file->id, 'person' => null, 'method' => 'deleted', 'trigger' => 'retention', 'rule' => 'retention.x',
        'value' => '1', 'files' => 1, 'run' => (string) Str::uuid7(), 'at' => '2027-01-15T05:00:00.000000Z'];
    app(OutsideLog::class)->write(2, $this->clock->now()->addDay(), app(OutsideLog::class)->read(1)['sha256'], [$line($held), $line($free)]);

    expect(w25q_replay())->toBe(1)->and(w25q_proof()['left'])->toBe(['files' => 1])
        ->and($held->refresh()->deleted_at)->toBeNull()->and($free->refresh()->deleted_at)->not->toBeNull();
});

it('leaves an application with the reviewers that is with them in the copy', function (): void {
    $doctor = ApplicationErasureFixtures::application('under_review');
    $line = ['id' => (string) Str::uuid7(), 'type' => 'doctors', 'record' => $doctor->id, 'person' => null, 'method' => 'tombstoned', 'trigger' => 'retention', 'rule' => 'doctors.draft_keep_days', 'value' => '30',
        'files' => 0, 'run' => (string) Str::uuid7(), 'at' => '2027-01-15T05:00:00.000000Z'];
    app(OutsideLog::class)->write(2, $this->clock->now()->addDay(), app(OutsideLog::class)->read(1)['sha256'], [$line]);

    expect(w25q_replay())->toBe(1)->and(w25q_proof())->toMatchArray(['waiting' => ["doctors {$doctor->id}: under_review"], 'failed' => []])
        ->and(w25q_replay(confirmed: true))->toBe(0)->and($doctor->refresh()->status)->toBe('under_review');
});

/** One night buries several applications in one run. */
it('does not let the one that waits hide the others of the same night', function (string $status, bool $isHeld, bool $goes): void {
    $waits = ApplicationErasureFixtures::application($isHeld ? 'draft' : 'under_review');
    if ($isHeld) {
        LegalHold::factory()->create(['person_id' => Person::factory()->create(['user_id' => $waits->user_id])->id, 'consult_id' => null, 'released_at' => null]);
    }
    $other = ApplicationErasureFixtures::application($status);
    $run = (string) Str::uuid7();
    $line = static fn (Doctor $doctor): array => ['id' => (string) Str::uuid7(), 'type' => 'doctors', 'record' => $doctor->id, 'person' => null, 'method' => 'tombstoned', 'trigger' => 'retention',
        'rule' => 'doctors.draft_keep_days', 'value' => '30', 'files' => 0, 'run' => $run, 'at' => '2027-01-15T05:00:00.000000Z'];
    app(OutsideLog::class)->write(2, $this->clock->now()->addDay(), app(OutsideLog::class)->read(1)['sha256'], [$line($waits), $line($other)]);

    expect(w25q_replay())->toBe(1)->and(w25q_proof()[$isHeld ? 'held' : 'waiting'])->toHaveCount(1)->and(w25q_proof()['failed'])->toBe($goes ? [] : ["doctors {$other->id}"])
        ->and(Doctor::query()->whereKey($other->id)->whereNull('erased_at')->exists())->toBe(! $goes)
        ->and(w25q_replay(confirmed: true))->toBe($goes ? 0 : 1);
})->with(['one waits, the other goes' => ['draft', false, true], 'one is held, the other goes' => ['draft', true, true], 'one waits, the other cannot go' => ['approved', false, false]]);
