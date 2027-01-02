<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\People\Contracts\WayBack;
use App\Core\Time\DateFormat;
use App\Models\User;
use App\Modules\Accounts\Jobs\RunDueDeletionsJob;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\DataRequestRows;
use App\Modules\Accounts\Support\DeletionChecks;
use App\Modules\Accounts\Support\Erasure\ErasureLog;
use App\Modules\Accounts\Support\Erasure\FailedDeletion;
use App\Modules\Accounts\Support\SwitchedOff;
use App\Modules\Doctors\Actions\Application\WithdrawApplication;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\ErasureDay;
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
use Tests\Support\FlowsFixtures;
use Tests\Support\LocalBuckets;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;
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
    $this->withoutVite();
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

it('closes the request that was open in the copy, and opens one of its own', function (string $status): void {
    $app = PeopleFixtures::app($this->user);
    $asked = DeletionFixtures::asked($this->person, $this->user, ['status' => $status]);
    w25q_lost($this->person);

    expect(w25q_replay())->toBe(1)->and($asked->refresh()->status)->toBe($status)
        ->and(w25q_replay(confirmed: true))->toBe(0)->and(w25q_isSeen($this->person))->toBeFalse()->and($this->user->refresh()->status)->toBe('closed')->and($asked->refresh()->status)->toBe('cancelled');
    PeopleFixtures::api('get', '/api/v1/me/data-requests', [], $app)->assertUnauthorized();
    $request = DataRightsRequest::query()->where('person_id', $this->person->id)->where('status', 'switched_off')->sole();
    // The database gives everybody who is switched off fourteen days, and asks who said yes.
    expect($request->only(['origin', 'accepted_by']))->toBe(['origin' => 'restore', 'accepted_by' => $this->admin->id])
        ->and($request->erase_after?->greaterThan($this->clock->now()->addDays(14)))->toBeTrue();
})->with(['received', 'in_progress', 'waiting_patient']);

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

/** The line of an application, and of everything that went with it. @return list<array<string, mixed>> */
function w25q_application(Doctor $doctor, string $run, string $rule = 'doctors.draft_keep_days', array $records = [], array $files = []): array
{
    $line = static fn (string $type, string $record, string $method): array => ['id' => (string) Str::uuid7(), 'type' => $type, 'record' => $record, 'person' => null, 'method' => $method,
        'trigger' => 'retention', 'rule' => $rule, 'value' => '30', 'files' => $type === 'files' ? 1 : 0, 'run' => $run, 'at' => '2027-01-15T05:00:00.000000Z'];
    $lines = [$line('doctors', $doctor->id, 'tombstoned'), $line('users', (string) $doctor->user_id, 'tombstoned')];
    foreach ([...$records, 'files' => $files] as $table => $ids) {
        array_push($lines, ...array_map(static fn (string $id): array => $line($table, $id, 'deleted'), $ids));
    }

    return $lines;
}

function w25q_outside(array $lines): void
{
    app(OutsideLog::class)->write(2, test()->clock->now()->addDay(), app(OutsideLog::class)->read(1)['sha256'], $lines);
}

function w25q_hold(Doctor $doctor): void
{
    $patient = ApplicationErasureFixtures::patientWithTheNumberOf($doctor->user);
    LegalHold::factory()->create(['person_id' => Person::query()->where('user_id', $patient->id)->value('id'), 'consult_id' => null, 'released_at' => null]);
}

/** Every application of a night is buried in one run. The one that stays keeps what hangs on it, and hides nobody. */
it('keeps the papers of the application that is held, and erases the others of the same night', function (bool $isFirst): void {
    ['doctor' => $held, 'files' => $heldFiles, 'records' => $heldRows] = ApplicationErasureFixtures::everywhere();
    ['doctor' => $other, 'files' => $otherFiles, 'records' => $otherRows] = ApplicationErasureFixtures::everywhere();
    w25q_hold($held);
    $run = (string) Str::uuid7();
    $ids = static fn (array $files): array => array_map(static fn (StoredFile $file): string => $file->id, $files);
    $one = w25q_application($held, $run, records: $heldRows, files: $ids($heldFiles));
    $two = w25q_application($other, $run, records: $otherRows, files: $ids($otherFiles));
    w25q_outside($isFirst ? [...$one, ...$two] : [...$two, ...$one]);

    expect(w25q_replay())->toBe(1)->and(w25q_proof())->toMatchArray(['held' => ["doctors {$held->id}"], 'failed' => [], 'left' => [], 'erased' => 1])
        ->and(ApplicationErasureFixtures::isErased($other))->toBeTrue()->and(ApplicationErasureFixtures::isErased($held))->toBeFalse()
        ->and(User::query()->findOrFail($held->user_id)->status)->not->toBe('erased')->and(User::query()->findOrFail($other->user_id)->status)->toBe('erased')
        ->and(StoredFile::query()->whereIn('id', $ids($heldFiles))->whereNotNull('deleted_at')->count())->toBe(0)
        ->and(StoredFile::query()->whereIn('id', $ids($otherFiles))->whereNull('deleted_at')->count())->toBe(0)
        ->and(w25q_replay(confirmed: true))->toBe(0);

    // The log says "gone" of everything that went, and of nothing that stays.
    $said = DB::table('deletion_logs')->whereIn('id', array_column([...$one, ...$two], 'id'))->pluck('id')->all();
    expect(array_values(array_intersect(array_column($one, 'id'), $said)))->toBe([])->and(array_diff(array_column($two, 'id'), $said))->toBe([]);
})->with(['the held one first' => [true], 'the held one last' => [false]]);

it('names the one application that breaks, erases the others of that night, and takes no file of the broken one', function (): void {
    // In the copy this one is a doctor who works: nothing of ours erases that.
    $works = Doctor::factory()->create(['status' => 'approved']);
    $file = w25q_file(Person::factory()->create());
    DB::table('doctors')->where('id', $works->id)->update(['photo_file_id' => $file->id]);
    $other = ApplicationErasureFixtures::application('draft');
    $run = (string) Str::uuid7();
    w25q_outside([...w25q_application($works, $run, files: [$file->id]), ...w25q_application($other, $run)]);

    expect(w25q_replay(confirmed: true))->toBe(1)->and(w25q_proof()['failed'])->toContain("doctors {$works->id}")->not->toContain("doctors {$other->id}")
        ->and(ApplicationErasureFixtures::isErased($other))->toBeTrue()->and($file->refresh()->deleted_at)->toBeNull();
});

it('erases an application again whatever its review status, for each of the four rules', function (string $status, string $rule): void {
    ['doctor' => $doctor, 'files' => $files] = ApplicationErasureFixtures::everywhere($status);
    w25q_outside(w25q_application($doctor, (string) Str::uuid7(), $rule));

    expect(w25q_replay())->toBe(0)->and(w25q_proof())->toMatchArray(['erased' => 1, 'waiting' => [], 'failed' => []])->and(ApplicationErasureFixtures::isErased($doctor))->toBeTrue()
        ->and(User::query()->findOrFail($doctor->user_id)->status)->toBe('erased')
        ->and(StoredFile::query()->whereIn('id', array_column($files, 'id'))->whereNull('deleted_at')->count())->toBe(0);
})->with(['applied', 'under_review', 'changes_requested', 'draft'])
    ->with([WithdrawApplication::RULE, ErasureDay::DRAFT_RULE, ErasureDay::REJECTED_RULE, ErasureDay::OVERRIDE_RULE]);

it('touches nothing of an application with the reviewers that is under a legal hold', function (): void {
    $doctor = ApplicationErasureFixtures::application('under_review');
    w25q_hold($doctor);
    w25q_outside(w25q_application($doctor, (string) Str::uuid7(), WithdrawApplication::RULE));

    expect(w25q_replay())->toBe(1)->and(w25q_proof()['held'])->toBe(["doctors {$doctor->id}"])->and($doctor->refresh()->status)->toBe('under_review')
        ->and(DB::table('doctor_status_history')->where('doctor_id', $doctor->id)->where('to_status', 'changes_requested')->count())->toBe(0);
});

/** A parent, their child with an order that runs, and nothing in the copy about a deletion. @return array{0: User, 1: Person, 2: ServiceOrder} */
function w25q_child(): array
{
    [$parent, $own] = BookingFixtures::signedUp();
    $child = PeopleFixtures::dependant(PeopleFixtures::group($own));
    $order = Svc::unpaid($parent, $child->id, 1000, Svc::lab());
    Svc::paid($parent, $order->id, 1000);

    return [$parent->refresh(), $child, $order];
}

it('goes the whole way for somebody of whom the copy knows no request', function (bool $isChild): void {
    [$login, $person, $order] = $isChild ? w25q_child() : [$this->user, $this->person, $this->order];
    $phone = (string) $login->phone_enc;
    w25q_lost($person);
    expect(w25q_replay())->toBe(1)->and(w25q_proof()['waiting'])->toBe(["persons {$person->id}: live_order"])
        // The app stays shut: nothing is written for them yet.
        ->and(DataRightsRequest::query()->where('person_id', $person->id)->count())->toBe(0)
        ->and(w25q_replay(confirmed: true))->toBe(0)->and(app()->isDownForMaintenance())->toBeFalse()->and(w25q_isSeen($person))->toBeFalse();
    $request = DataRightsRequest::query()->where('person_id', $person->id)->sole();
    expect($request->only(['status', 'origin', 'accepted_by']))->toBe(['status' => 'switched_off', 'origin' => 'restore', 'accepted_by' => $this->admin->id]);

    // Twice confirmed is one wait and one text, with its last day in it.
    expect(w25q_replay(confirmed: true))->toBe(0);
    $texts = AccessFixtures::texts($phone, 'accounts.restored_deletion_accepted');
    expect($texts)->toHaveCount(1)->and($texts[0])->toContain(DateFormat::date($request->erase_after))->not->toContain('রাখুন')
        ->and(DataRightsRequest::query()->where('person_id', $person->id)->sole()->erase_after?->equalTo($request->erase_after))->toBeTrue();

    w25q_close($order);
    $this->clock->set($request->erase_after->subDays(6));
    app(Partitions::class)->ensureAll();
    w25q_hourly();
    $request->refresh();
    expect($request->stopped_by)->toBeNull()->and($request->last_notice_at)->not->toBeNull()->and($person->refresh()->erased_at)->toBeNull()
        ->and(AccessFixtures::texts($phone, 'accounts.restored_deletion_last_notice'))->toHaveCount(1);
    $this->clock->set($request->erase_after->addHour());
    app(Partitions::class)->ensureAll();
    w25q_hourly();
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    expect($person->refresh()->erased_at)->not->toBeNull()->and($request->refresh()->status)->toBe('done')->and($login->refresh()->status)->toBe($isChild ? 'active' : 'erased');
})->with(['with a login' => [false], 'a child of a family' => [true]]);

/** @return list<array<string, mixed>> the lines of another one who was erased, in a run of their own */
function w25q_also(Person $person): array
{
    $of = ['person' => $person->id, 'run' => (string) Str::uuid7()];

    return [['type' => 'persons', 'record' => $person->id, ...$of], ...($person->user_id === null ? [] : [['type' => 'users', 'record' => $person->user_id, ...$of]])];
}

it('erases a whole family in whatever order the log has them: the last one is alone when the turn comes', function (bool $isChild): void {
    [$login, $holder] = BookingFixtures::signedUp();
    $family = PeopleFixtures::group($holder);
    if ($isChild) {
        $other = PeopleFixtures::dependant($family);
    } else {
        [, $other] = PeopleFixtures::patient('Karim Ali');
        PeopleFixtures::adult($family, $other);
        // Nobody who could take the family over.
        User::query()->whereKey($other->user_id)->update(['status' => 'locked']);
    }
    w25q_lost($holder, w25q_also($other));

    expect(w25q_replay())->toBe(0, (string) json_encode(w25q_proof()))->and(w25q_proof()['erased'])->toBe(2)
        ->and($holder->refresh()->erased_at)->not->toBeNull()->and($other->refresh()->erased_at)->not->toBeNull()->and($login->refresh()->status)->toBe('erased');
})->with(['a child' => [true], 'another adult who cannot take the family over' => [false]]);

it('keeps the door shut for an adult whose child cannot go yet, and says both', function (): void {
    [$login, $child, $order] = w25q_child();
    $parent = Person::query()->where('user_id', $login->id)->sole();
    w25q_lost($parent, w25q_also($child));

    expect(w25q_replay())->toBe(1)->and(w25q_proof())->toMatchArray(['erased' => 0, 'waiting' => ["persons {$parent->id}: last_adult", "persons {$child->id}: live_order"], 'left' => [], 'emptied' => []])
        ->and(app()->isDownForMaintenance())->toBeTrue()->and(DataRightsRequest::query()->whereIn('person_id', [$parent->id, $child->id])->count())->toBe(0);

    // The word of an admin switches off, and nobody may switch off an adult whose child is still there: the door stays shut, and nobody sees them.
    expect(w25q_replay(confirmed: true))->toBe(1)->and(w25q_proof()['failed'])->toContain("persons {$parent->id}")->and(app()->isDownForMaintenance())->toBeTrue();

    // Somebody ends the order of the child by hand, as the runbook says: then both go.
    w25q_close($order);
    expect(w25q_replay())->toBe(0, (string) json_encode(w25q_proof()))
        ->and($parent->refresh()->erased_at)->not->toBeNull()->and($child->refresh()->erased_at)->not->toBeNull();
});

it('is not stopped because nobody of the family is left, or because the login is locked', function (bool $isChild): void {
    [$login, $person, $order] = $isChild ? w25q_child() : [$this->user, $this->person, $this->order];
    if ($isChild) {
        // Whoever looks after the child cannot sign in: nobody could press Keep, and here nobody has to.
        $login->forceFill(['status' => 'locked'])->save();
    }
    w25q_lost($person);
    w25q_replay(confirmed: true);
    if (! $isChild) {
        $login->refresh()->forceFill(['status' => 'locked'])->save();
    }
    w25q_close($order);
    $request = DataRightsRequest::query()->where('person_id', $person->id)->sole();
    $stop = DB::transaction(fn () => app(DeletionChecks::class)->atEnd($request));

    expect($stop)->toBeNull();
})->with(['with a login' => [false], 'a child of a family' => [true]]);

it('can be kept or taken back by nobody', function (): void {
    [$parent, $child] = w25q_child();
    w25q_lost($child);
    w25q_replay(confirmed: true);
    $request = DataRightsRequest::query()->where('person_id', $child->id)->sole();
    PeopleFixtures::api('post', "/api/v1/data-requests/{$request->id}/keep", [], PeopleFixtures::app($parent))->assertStatus(409);
    $row = app(DataRequestRows::class)->forPage([$request], $parent)[0];
    expect($row['switchedOff']['keepUrl'])->toBeNull()->and($row['cancelUrl'])->toBeNull();

    RightsFixtures::panel($this->admin, stepUp: true);
    $this->post("/admin/data-requests/{$request->id}/undo-accept", ['reason' => 'I think this was wrong']);
    expect($request->refresh()->status)->toBe('switched_off')->and(w25q_isSeen($child))->toBeFalse();
});

it('answers their sign-in as that of a number whose account was deleted', function (): void {
    w25q_lost($this->person);
    w25q_replay(confirmed: true);
    $answer = FlowsFixtures::apiSignIn($this->user->refresh());

    expect($answer->status())->toBe(409)->and($answer->json('code') ?? $answer->json('type') ?? $answer->getContent())->toContain('number_had_account')
        ->and(app(WayBack::class)->of($this->user->id))->toBeNull();
});

it('takes the way back also from a deletion that was already accepted in the copy, once, and keeps its days', function (bool $isChild): void {
    [$login, $person, $order] = $isChild ? w25q_child() : [$this->user, $this->person, $this->order];
    $request = DeletionFixtures::off($person, $login);
    $dates = $request->only(['requested_by', 'accepted_by', 'switched_off_at', 'erase_after']);
    // They stood before "keep my account" when the system was lost.
    $ticket = $isChild ? null : (string) FlowsFixtures::apiSignIn($login->refresh())->assertJsonPath('gate', 'switched_off')->json('ticket');
    w25q_lost($person);
    expect(w25q_replay())->toBe(1)->and($request->refresh()->origin)->toBe('request')
        ->and(w25q_replay(confirmed: true))->toBe(0)->and(w25q_replay(confirmed: true))->toBe(0)
        ->and($request->refresh()->only(['status', 'origin']))->toBe(['status' => 'switched_off', 'origin' => 'restore'])->and($request->only(array_keys($dates)))->toEqual($dates)
        ->and(DataRightsRequest::query()->where('person_id', $person->id)->count())->toBe(1);
    $audits = AccessFixtures::audits('deletion.restored');
    expect($audits)->toHaveCount(1)->and($audits[0]->subject_id)->toBe($request->id);

    if ($isChild) {
        PeopleFixtures::api('post', "/api/v1/data-requests/{$request->id}/keep", [], PeopleFixtures::app($login))->assertStatus(409);
    } else {
        $kept = $this->postJson('/api/v1/auth/gates/keep-account', ['ticket' => $ticket, 'choice' => 'keep']);
        expect($kept->status())->toBeGreaterThanOrEqual(400)->toBeLessThan(500);
        FlowsFixtures::apiSignIn($login->refresh())->assertStatus(409);
    }
    RightsFixtures::panel($this->admin, stepUp: true);
    $this->post("/admin/data-requests/{$request->id}/undo-accept", ['reason' => 'I think this was wrong']);
    expect($request->refresh()->status)->toBe('switched_off')->and(w25q_isSeen($person))->toBeFalse();

    w25q_close($order);
    $phone = (string) $login->refresh()->phone_enc;
    $this->clock->set($request->erase_after->subDays(6));
    app(Partitions::class)->ensureAll();
    w25q_hourly();
    // The notice gives full days once more, so the last day is read again.
    expect(AccessFixtures::texts($phone, 'accounts.restored_deletion_last_notice'))->toHaveCount(1);
    $this->clock->set($request->refresh()->erase_after->addHour());
    app(Partitions::class)->ensureAll();
    w25q_hourly();
    expect($person->refresh()->erased_at)->not->toBeNull()->and($request->refresh()->status)->toBe('done');
})->with(['with a login' => [false], 'a child of a family' => [true]]);

/** The last notice failed on three mornings, and nobody may take this deletion back. */
function w25q_untold(): DataRightsRequest
{
    w25q_lost(test()->person);
    w25q_replay(confirmed: true);
    w25q_close(test()->order);
    $request = DataRightsRequest::query()->where('person_id', test()->person->id)->sole();
    test()->clock->set($request->erase_after->subDays(6));
    app(Partitions::class)->ensureAll();
    foreach ([1, 2, 3] as $morning) {
        $request->refresh()->forceFill(['stopped_at' => null, 'stopped_by' => null])->save();
        app(FailedDeletion::class)->mark($request->id);
        test()->clock->advance('1 minute');
    }
    expect($request->refresh()->stopped_by)->toBe('notice_failed');

    return $request;
}

it('lets an admin send the last notice again after it failed three times, with the reason in the trail, and erases after its full days', function (): void {
    $request = w25q_untold();
    $phone = (string) $this->user->refresh()->phone_enc;
    RightsFixtures::panel($this->admin, stepUp: true);
    $page = fn (): array => PeopleFixtures::page("/admin/data-requests/{$request->id}")[1];
    expect($page()['actions'])->toMatchArray(['undoAccept' => null, 'noticeAgain' => url("/admin/data-requests/{$request->id}/notice-again")])
        ->and($page()['request']['switchedOff']['stopped']['reason'])->not->toContain('undo the accept')->toContain('send');

    $this->post("/admin/data-requests/{$request->id}/notice-again", ['reason' => 'The number works again'])->assertRedirect();
    expect($request->refresh()->only(['status', 'stopped_by', 'stopped_at', 'last_notice_at']))->toBe(['status' => 'switched_off', 'stopped_by' => null, 'stopped_at' => null, 'last_notice_at' => null]);
    $audits = AccessFixtures::audits('deletion.resumed');
    expect($audits)->toHaveCount(1)->and($audits[0]->subject_id)->toBe($request->id)->and($audits[0]->actor_user_id)->toBe($this->admin->id)->and($audits[0]->reason)->toBe('The number works again');

    w25q_hourly();
    expect(AccessFixtures::texts($phone, 'accounts.restored_deletion_last_notice'))->toHaveCount(1)->and($request->refresh()->last_notice_at)->not->toBeNull()
        ->and($request->erase_after->greaterThan($this->clock->now()->addDays(3)))->toBeTrue()->and($this->person->refresh()->erased_at)->toBeNull()
        ->and($page()['actions']['noticeAgain'])->toBeNull();
    $this->clock->set($request->erase_after->addHour());
    app(Partitions::class)->ensureAll();
    w25q_hourly();
    expect($this->person->refresh()->erased_at)->not->toBeNull();
});

it('gives one more try for each time it is asked: when that one fails too, the request stops again and staff hear it', function (): void {
    $request = w25q_untold();
    RightsFixtures::panel($this->admin, stepUp: true);
    $this->post("/admin/data-requests/{$request->id}/notice-again", ['reason' => 'The number works again']);
    app(FailedDeletion::class)->mark($request->id);

    expect($request->refresh()->stopped_by)->toBe('notice_failed');
});

it('sends no notice again for anything else, nor for anybody else, nor without a reason', function (Closure $change, string $as, array $sent, string $field): void {
    $request = w25q_untold();
    $change($request);
    $before = $request->refresh()->only(['status', 'stopped_by', 'origin']);
    RightsFixtures::panel($as === 'ADM' ? $this->admin : AccessFixtures::staff([$as]), stepUp: true);
    $answer = $this->postJson("/admin/data-requests/{$request->id}/notice-again", $sent);

    expect($answer->status())->toBe(['FORBIDDEN' => 403, 'reason' => 422, 'noticeAgain' => 409][$field])
        ->and($request->refresh()->only(['status', 'stopped_by', 'origin']))->toBe($before)->and(AccessFixtures::audits('deletion.resumed'))->toHaveCount(0);
})->with([
    'stopped for another reason' => [fn (DataRightsRequest $request) => $request->forceFill(['stopped_by' => 'legal_hold'])->save(), 'ADM', ['reason' => 'The number works again'], 'noticeAgain'],
    'not stopped' => [fn (DataRightsRequest $request) => $request->forceFill(['stopped_by' => null, 'stopped_at' => null])->save(), 'ADM', ['reason' => 'The number works again'], 'noticeAgain'],
    'one that can be undone' => [fn (DataRightsRequest $request) => $request->forceFill(['origin' => 'request'])->save(), 'ADM', ['reason' => 'The number works again'], 'noticeAgain'],
    'operations' => [fn () => null, 'OPS', ['reason' => 'The number works again'], 'FORBIDDEN'],
    'no reason' => [fn () => null, 'ADM', ['reason' => 'short'], 'reason'],
]);
