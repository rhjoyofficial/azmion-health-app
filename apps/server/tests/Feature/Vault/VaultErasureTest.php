<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\PersonDataMap;
use App\Models\User;
use App\Modules\Accounts\Actions\DataRights\RunDeletion;
use App\Modules\Accounts\Jobs\DeleteErasedFilesJob;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\DoctorShares;
use App\Modules\Accounts\Support\SwitchedOff;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Services\Models\InsuranceClaim;
use App\Modules\Vault\Actions\Timeline\WriteTimelineEntry;
use App\Modules\Vault\DataRights\VaultSection;
use App\Modules\Vault\Jobs\PurgeDeletedVaultFilesJob;
use App\Modules\Vault\Jobs\SweepVaultFilesJob;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Models\TimelineEntry;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Models\VaultItemPage;
use App\Modules\Vault\Support\TimelineRef;
use App\Modules\Vault\Support\UnknownFileReference;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\ActingFor;
use Tests\Support\ContentFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPapers;

/*
 * What the end of a deletion does to the vault (plan-WP-18 decision 52): what the person gave us goes, what a doctor or a lab
 * made or used stays. Everything goes through RunDeletion, the one door, on an account that is still switched off.
 */

beforeEach(function (): void {
    $this->clock = VaultFixtures::boot();
    DeletionFixtures::everythingIsBuilt();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->erase = fn (?Person $person = null, ?User $askedBy = null): DataRightsRequest => ErasureFixtures::run(ErasureFixtures::due($this->clock, $person ?? $this->person, $askedBy));
    $this->purge = fn () => app()->call([new PurgeDeletedVaultFilesJob, 'handle']);
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** @return list<string> the live files of this person */
function verLive(Person $person): array
{
    return DB::table('files')->where('owner_person_id', $person->id)->whereNull('deleted_at')->orderBy('id')->pluck('id')->all();
}

/** The files the erasure handed to the job that deletes them. @return list<string> */
function verHanded(): array
{
    return Queue::pushed(DeleteErasedFilesJob::class)->flatMap(fn (DeleteErasedFilesJob $job): array => $job->fileIds)->sort()->values()->all();
}

/** A consult that is over: a booking that still runs stops a deletion (WP-12). */
function verConsult(Person $person): string
{
    return Consult::factory()->create(['booking_id' => Booking::factory()->create(['person_id' => $person->id, 'status' => 'completed'])->id])->id;
}

// ---- the papers ----

it('empties every upload, whoever added it, and leaves neither its bytes nor its title', function (): void {
    $nurse = ActingFor::asCaregiver($this->person, ['vault_all']);
    $items = [
        VaultPapers::paper($this->person, 2, ['title' => 'HIV test', 'original_file_id' => VaultPapers::file($this->person->id, 'the pdf', 'application/pdf')->id], withBytes: true),
        VaultPapers::paper($this->person, 1, ['title' => 'Added by the nurse', 'uploaded_by' => $nurse->id], withBytes: true),
        VaultPapers::paper($this->person, 1, ['title' => 'Hidden long ago', 'status' => 'hidden'], withBytes: true),
    ];
    $files = array_merge(...array_map(VaultPapers::filesOf(...), $items));

    $request = ($this->erase)();

    expect($request->status)->toBe('done')
        ->and($files)->toHaveCount(5)
        ->and(verLive($this->person))->toBe([])
        ->and(array_filter($files, VaultPapers::hasObject(...)))->toBe([])
        ->and(TimelineEntry::query()->where('person_id', $this->person->id)->count())->toBe(0);
    foreach ($items as $item) {
        // The pages stay until the purge has seen that the bytes are gone.
        expect($item->refresh()->only(['title', 'status', 'purged_at']))->toBe(['title' => 'Deleted item', 'status' => 'deleted', 'purged_at' => null])
            ->and($item->deleted_at?->equalTo($this->clock->now()))->toBeTrue()
            ->and($item->pages()->count())->toBeGreaterThan(0);
    }
    expect(ErasureFixtures::log($this->person))->toMatchArray(['files deleted' => 5, 'vault_items anonymised' => 3, 'timeline_entries deleted' => 3])
        ->and(ErasureFixtures::outcome($request))->toMatchArray(['vault_items' => ['3 anonymised (title,files)', '0 kept (kept restricted under the tombstone, BR-13, plan-WP-18 decision 52)']])
        ->and((string) $request->outcome_enc)->not->toContain('HIV');

    ($this->purge)();

    expect(VaultItem::query()->where('person_id', $this->person->id)->whereNull('purged_at')->count())->toBe(0)
        ->and(VaultItemPage::query()->count())->toBe(0)
        ->and(ErasureFixtures::log($this->person)['files deleted'])->toBe(5);
});

it('finishes a paper the person had deleted, and keeps the day of that delete', function (): void {
    $deleted = $this->clock->now()->subDay();
    $item = VaultPapers::paper($this->person, 1, ['title' => 'HIV test', 'status' => 'deleted', 'deleted_at' => $deleted], withBytes: true);
    $purged = VaultPapers::paper($this->person, 0, ['title' => 'Deleted item', 'status' => 'deleted', 'deleted_at' => $deleted, 'purged_at' => $deleted]);
    $before = $purged->updated_at;

    ($this->erase)();

    expect($item->refresh()->title)->toBe('Deleted item')
        ->and($item->deleted_at?->equalTo($deleted))->toBeTrue()
        ->and(verLive($this->person))->toBe([])
        ->and($purged->refresh()->updated_at->equalTo($before))->toBeTrue();
});

it('keeps a paper that care rests on, with its title, its files and its place on the timeline', function (Closure $rests, string $status): void {
    $item = VaultPapers::paper($this->person, 2, ['title' => 'Old report', 'status' => $status, 'deleted_at' => $status === 'deleted' ? now() : null]);
    $rests($item, $this->person);
    $files = array_column(VaultPapers::filesOf($item), 'id');
    $gone = VaultPapers::paper($this->person, 1);

    $request = ($this->erase)();
    ($this->purge)();

    expect($item->refresh()->only(['title', 'status', 'purged_at']))->toBe(['title' => 'Old report', 'status' => $status, 'purged_at' => null])
        ->and($item->pages()->count())->toBe(2)
        ->and(verLive($this->person))->toBe(collect($files)->sort()->values()->all())
        ->and(TimelineEntry::query()->where('person_id', $this->person->id)->pluck('ref_id')->all())->toBe([$item->id])
        ->and($gone->refresh()->title)->toBe('Deleted item')
        ->and(ErasureFixtures::outcome($request)['vault_items'][1])->toStartWith('1 kept')
        ->and(ErasureFixtures::outcome($request)['files'][0])->toStartWith('2 kept');
})->with([
    'the evidence of a prescription' => [fn (VaultItem $item) => PrescriptionItem::factory()->create(['prior_evidence_vault_item_id' => $item->id])],
    'a paper of a consult' => [fn (VaultItem $item, Person $person) => $item->forceFill(['consult_id' => verConsult($person)])->save()],
    'a paper a doctor or a lab made' => [fn (VaultItem $item) => $item->forceFill(['source' => 'partner_lab'])->save()],
])->with(['active', 'deleted']);

it('ends the share with a doctor', function (): void {
    $item = VaultPapers::paper($this->person);
    VaultFixtures::shareWithDoctor($item, VaultFixtures::doctor()[1], $this->clock->now()->addDays(90));
    expect(app(DoctorShares::class)->live($this->person->id))->toHaveCount(1);

    ($this->erase)();

    expect(app(DoctorShares::class)->live($this->person->id))->toBe([])
        ->and($item->refresh()->status)->toBe('deleted');
});

// ---- the files ----

it('takes a page that never got its row, and leaves the paper of an insurance claim', function (): void {
    $orphan = VaultPapers::file($this->person->id, 'nobody names me');
    $claimPaper = VaultPapers::row($this->person->id, values: ['object_key' => "persons/{$this->person->id}/2027/01/claim"]);
    $item = VaultPapers::paper($this->person, 2);
    [$claimedPage, $freePage] = $item->pages()->pluck('file_id')->all();
    $claim = InsuranceClaim::factory()->create(['person_id' => $this->person->id]);
    DB::update('UPDATE insurance_claims SET document_file_ids = ?::uuid[] WHERE id = ?', ['{'.$claimPaper.','.$claimedPage.'}', $claim->id]);

    ($this->erase)();
    expect(verLive($this->person))->toBe(collect([$claimPaper, $claimedPage])->sort()->values()->all())
        ->and(VaultPapers::hasObject($orphan))->toBeFalse()
        ->and(VaultPapers::live([$freePage]))->toBe([])
        ->and($item->refresh()->title)->toBe('Deleted item');

    ($this->purge)();
    expect(verLive($this->person))->toHaveCount(2);
});

it('takes no file of another bucket and none of somebody else', function (): void {
    Queue::fake([DeleteErasedFilesJob::class]);
    $mine = VaultPapers::row($this->person->id);
    $export = ErasureFixtures::file($this->person);
    VaultPapers::row(PeopleFixtures::patient('Other One')[1]->id);

    $request = ($this->erase)();

    // The export is handed over by accounts.requests.
    expect(verHanded())->toBe(collect([$mine, $export])->sort()->values()->all())
        ->and(ErasureFixtures::outcome($request)['files'])->toBe(['1 to be deleted', '0 kept (another record names them: it decides how long they stay, plan-WP-18 decision 52)', '1 to be deleted']);
});

it('leaves no name of a file behind, also not of one that was deleted before', function (): void {
    $name = fn (string $file): bool => DB::table('files')->where('id', $file)->whereNotNull('original_name_enc')->exists();
    $named = function (?string $deletedAt = null): string {
        $file = VaultPapers::file($this->person->id, 'a page');
        $file->forceFill(['original_name_enc' => 'hiv-karim.pdf', 'deleted_at' => $deletedAt])->save();

        return $file->id;
    };
    [$live, $old, $kept] = [$named(), $named('2027-01-01 00:00:00+00'), $named()];
    VaultFixtures::item($this->person, ['file_id' => $kept, 'consult_id' => verConsult($this->person), 'source' => 'consult']);
    expect(array_map($name, [$live, $old, $kept]))->toBe([true, true, true]);

    ($this->erase)();

    expect(array_map($name, [$live, $old, $kept]))->toBe([false, false, true]);
});

it('leaves the names of living files in other buckets to the sections of their modules', function (): void {
    $named = function (string $bucket, ?string $deletedAt = null): string {
        $file = ErasureFixtures::file($this->person, $bucket);
        DB::table('files')->where('id', $file)->update(['original_name_enc' => 'sealed name', 'deleted_at' => $deletedAt]);

        return $file;
    };
    $living = array_map(fn (string $bucket): string => $named($bucket), ['clinical-docs', 'recordings', 'exports']);
    $deleted = array_map(fn (string $bucket): string => $named($bucket, '2027-01-01 00:00:00+00'), ['clinical-docs', 'recordings', 'exports']);
    $ctx = new ErasureContext(new ErasureRun('data_rights', 'data_rights.deletion_request', 'test', (string) Str::uuid7()), $this->person->id, $this->user->id);

    // By itself: RunDeletion refuses a person who has a living file in a bucket that no section deletes.
    DB::transaction(fn () => app(VaultSection::class)->erase($this->person->id, $ctx));

    expect(DB::table('files')->whereNotNull('original_name_enc')->orderBy('id')->pluck('id')->all())->toBe(collect($living)->sort()->values()->all())
        ->and(DB::table('files')->whereIn('id', $deleted)->whereNull('original_name_enc')->count())->toBe(3);
});

it('is finished by the hourly jobs when the job of the files does nothing', function (string $how): void {
    $item = VaultPapers::paper($this->person, 2, ['original_file_id' => VaultPapers::file($this->person->id, 'the pdf', 'application/pdf')->id], withBytes: true);
    $orphan = VaultPapers::file($this->person->id, 'nobody names me');
    $loose = VaultPapers::upload($this->user, $this->person, [1], withBytes: true)->pages[0]->file_id;
    $refused = $item->pages()->value('file_id');
    Queue::fake([DeleteErasedFilesJob::class]);
    $request = ($this->erase)();
    $job = Queue::pushed(DeleteErasedFilesJob::class)->sole();
    if ($how === 'the storage refuses a page') {
        $storage = ErasureFixtures::storageRefuses($refused);
        expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class, 'the storage is down')
            ->and(verLive($this->person))->toBe([$refused]);
        $storage->down = false;
    } else {
        expect(verLive($this->person))->toHaveCount(5);
    }

    ($this->purge)();

    expect($item->refresh()->purged_at)->not->toBeNull()
        ->and($item->pages()->count())->toBe(0)
        ->and(array_values(array_diff(verLive($this->person), [$orphan->id, $loose])))->toBe([]);

    // What no paper names is found by the sweep, once it is a day old.
    $this->clock->advance('2 days');
    app()->call([new SweepVaultFilesJob(full: true), 'handle']);

    expect(verLive($this->person))->toBe([])
        ->and($request->refresh()->status)->toBe('done');
})->with(['the job was lost', 'the storage refuses a page']);

it('writes nothing when a column with a file in it is not in the list', function (): void {
    $item = VaultPapers::paper($this->person, 1, ['title' => 'Blood test']);
    $request = ErasureFixtures::due($this->clock, $this->person);
    DB::statement('CREATE TABLE ver_planted (id uuid PRIMARY KEY, scan_file_id uuid)');

    expect(fn () => ErasureFixtures::run($request))->toThrow(UnknownFileReference::class)
        ->and($item->refresh()->title)->toBe('Blood test')
        ->and($request->refresh()->status)->toBe('switched_off')
        ->and($this->person->refresh()->erased_at)->toBeNull()
        ->and(verLive($this->person))->toHaveCount(1);
});

// ---- the uploads ----

it('deletes every upload of the person, and the open ones this login began for somebody else', function (): void {
    Queue::fake([DeleteErasedFilesJob::class]);
    $group = PeopleFixtures::group($this->person);
    [$father, $fatherPerson] = PeopleFixtures::patient('Karim Ali');
    PeopleFixtures::adult($group, $fatherPerson);
    $child = PeopleFixtures::dependant($group);
    $kept = VaultPapers::paper($this->person, 1);
    $kept->forceFill(['consult_id' => verConsult($this->person)])->save();
    $confirmed = UploadSession::factory()->create(['person_id' => $this->person->id, 'status' => 'confirmed', 'vault_item_id' => $kept->id]);
    $kept->pages()->update(['upload_session_id' => $confirmed->id]);
    $byFather = VaultPapers::upload($father, $this->person, [1, 2]);
    $forChild = VaultPapers::upload($this->user, $child, [1]);
    $childPage = (string) $forChild->pages[0]->file_id;
    $savedForChild = UploadSession::factory()->create(['person_id' => $child->id, 'user_id' => $this->user->id, 'status' => 'confirmed', 'vault_item_id' => VaultPapers::paper($child)->id]);
    $fathersOwn = VaultPapers::upload($father, $child, [1]);

    ($this->erase)();

    expect(UploadSession::query()->orderBy('id')->pluck('id')->all())->toBe(collect([$savedForChild->id, $fathersOwn->id])->sort()->values()->all())
        ->and($kept->refresh()->pages()->sole()->upload_session_id)->toBeNull()
        ->and(VaultItemPage::query()->whereIn('upload_session_id', [$byFather->id, $forChild->id])->count())->toBe(0)
        ->and(VaultItemPage::query()->where('file_id', $childPage)->count())->toBe(0)
        // The file is the child's: the sweep deletes it, which asks for a legal hold on the child.
        ->and(verHanded())->toHaveCount(2)->not->toContain($childPage)
        ->and(VaultPapers::live([$childPage]))->toBe([$childPage]);

    $this->clock->advance('2 days');
    app()->call([new SweepVaultFilesJob(full: true), 'handle']);
    expect(VaultPapers::live([$childPage]))->toBe([]);
});

it('leaves the papers of a child to the child when the guardian who added them goes', function (): void {
    $group = PeopleFixtures::group($this->person);
    PeopleFixtures::adult($group, PeopleFixtures::patient('Karim Ali')[1]);
    $child = PeopleFixtures::dependant($group);
    $paper = VaultPapers::paper($child, 2, ['title' => 'Vaccine card', 'uploaded_by' => $this->user->id], withBytes: true);
    Observation::factory()->create(['person_id' => $child->id, 'entered_by' => $this->user->id]);

    ($this->erase)();
    ($this->purge)();

    expect($paper->refresh()->only(['title', 'status']))->toBe(['title' => 'Vaccine card', 'status' => 'active'])
        ->and(array_filter(VaultPapers::filesOf($paper), VaultPapers::hasObject(...)))->toHaveCount(2)
        ->and(Observation::query()->where('person_id', $child->id)->count())->toBe(1)
        ->and(TimelineEntry::query()->where('person_id', $child->id)->count())->toBe(1);
});

it('erases the vault of a child who has no login', function (): void {
    $child = PeopleFixtures::dependant(PeopleFixtures::group($this->person));
    $paper = VaultPapers::paper($child, 1, withBytes: true);
    $mothers = VaultPapers::paper($this->person, 1, ['title' => 'Paper of the mother'], withBytes: true);

    $request = ($this->erase)($child, $this->user);

    expect($request->status)->toBe('done')
        ->and($paper->refresh()->title)->toBe('Deleted item')
        ->and(verLive($child))->toBe([])
        ->and($mothers->refresh()->title)->toBe('Paper of the mother')
        ->and(verLive($this->person))->toHaveCount(1);
});

// ---- the values ----

it('deletes the values the person typed, except one that raised an alert, and keeps those of a doctor and a lab', function (): void {
    $value = fn (string $source): Observation => Observation::factory()->create(['person_id' => $this->person->id, 'source' => $source, 'label' => "typed as {$source}"]);
    $gone = [$value('report'), $value('wellness')];
    $kept = [$value('doctor'), $value('partner_lab'), $value('wellness')];
    $alert = CriticalAlert::factory()->handled('Called at nine')->create(['observation_id' => $kept[2]->id]);
    foreach ([...$gone, ...$kept] as $one) {
        app(WriteTimelineEntry::class)->handle($this->person->id, 'observation', TimelineRef::Observation, $one->id, $this->clock->now(), 'Value');
    }

    $request = ($this->erase)();

    $ids = collect($kept)->pluck('id')->sort()->values()->all();
    expect(Observation::query()->orderBy('id')->pluck('id')->all())->toBe($ids)
        ->and(TimelineEntry::query()->orderBy('ref_id')->pluck('ref_id')->all())->toBe($ids)
        ->and($alert->refresh()->outcome_note_enc)->toBe('Called at nine')
        ->and(ErasureFixtures::log($this->person)['observations deleted'])->toBe(2)
        ->and(ErasureFixtures::outcome($request)['observations'][0])->toBe('2 deleted')
        ->and(ErasureFixtures::outcome($request)['observations'][1])->toStartWith('3 kept')
        ->and(ErasureFixtures::outcome($request)['critical_alerts'][0])->toStartWith('1 kept');
});

it('deletes a value the machine read out of a paper that goes, and keeps one of a kept paper, one without a paper and one with an alert', function (): void {
    $read = fn (?VaultItem $paper): Observation => Observation::factory()->create(['person_id' => $this->person->id, 'source' => 'ocr', 'vault_item_id' => $paper?->id]);
    $own = VaultPapers::paper($this->person);
    $kept = VaultPapers::paper($this->person);
    $kept->forceFill(['consult_id' => verConsult($this->person)])->save();
    $purged = VaultPapers::paper($this->person, 0, ['title' => 'Deleted item', 'status' => 'deleted', 'deleted_at' => $this->clock->now(), 'purged_at' => $this->clock->now()]);
    $gone = [$read($own), $read($purged)];
    $stays = [$read($kept), $read(null), $read($own)];
    CriticalAlert::factory()->handled('Called at nine')->create(['observation_id' => $stays[2]->id]);
    foreach ([...$gone, ...$stays] as $one) {
        app(WriteTimelineEntry::class)->handle($this->person->id, 'observation', TimelineRef::Observation, $one->id, $this->clock->now(), 'Value');
    }

    $request = ($this->erase)();

    $ids = collect($stays)->pluck('id')->sort()->values()->all();
    expect(Observation::query()->orderBy('id')->pluck('id')->all())->toBe($ids)
        ->and(TimelineEntry::query()->where('ref_type', 'observation')->orderBy('ref_id')->pluck('ref_id')->all())->toBe($ids)
        ->and(ErasureFixtures::outcome($request)['observations'][0])->toBe('2 deleted')
        ->and(ErasureFixtures::outcome($request)['observations'][1])->toStartWith('3 kept');
});

// ---- when it may not run ----

it('touches nothing under a legal hold, also one that came after the accept', function (): void {
    $item = VaultPapers::paper($this->person, 1, ['title' => 'Blood test']);
    $upload = VaultPapers::upload($this->user, $this->person, [1]);
    $request = ErasureFixtures::due($this->clock, $this->person);
    LegalHold::factory()->create(['person_id' => $this->person->id]);

    ErasureFixtures::run($request);

    expect([$request->refresh()->status, $request->stopped_by])->toBe(['switched_off', 'legal_hold'])
        ->and($item->refresh()->title)->toBe('Blood test')
        ->and($upload->refresh()->status)->toBe('reduced')
        ->and(verLive($this->person))->toHaveCount(2)
        ->and(app(SwitchedOff::class)->isOff($this->person->id))->toBeTrue();
});

it('is what the map of personal data says: no row of the vault is left for later', function (): void {
    $map = new PersonDataMap;
    $rows = array_filter($map->rows(), fn (array $row): bool => $row['owner_wp'] === 'WP-18');
    $item = VaultPapers::paper($this->person);
    VaultPapers::upload($this->user, $this->person);
    Observation::factory()->create(['person_id' => $this->person->id, 'vault_item_id' => $item->id]);

    expect(array_keys($rows))->toBe(['vault_items.person_id', 'observations.person_id', 'timeline_entries.person_id', 'files.owner_person_id', 'upload_sessions.person_id', 'upload_sessions.user_id'])
        ->and(array_column($rows, 'implemented'))->toBe([true, true, true, true, true, true])
        ->and($rows['vault_items.person_id']['erase'])->toStartWith('keep_tombstoned: clinical items stay')
        ->and($rows['files.owner_person_id']['erase'])->toBe($rows['vault_items.person_id']['erase'])
        ->and($rows['observations.person_id']['erase'])->toStartWith('keep_tombstoned: values a doctor or a lab wrote')->toContain('read out of a paper that is emptied')
        ->and($rows['timeline_entries.person_id']['erase'])->toStartWith('keep_tombstoned: entries of kept items')
        ->and(array_values(array_intersect($map->unhandledFor($this->person->id, $this->user->id), ['vault_items', 'observations', 'timeline_entries', 'files', 'upload_sessions'])))->toBe([]);
});

// ---- how long it takes ----

it('erases a person with 100 papers of two pages fast enough for the one worker', function (): void {
    foreach (range(1, 100) as $number) {
        VaultPapers::paper($this->person, 2, ['title' => "Paper {$number}"], withBytes: true);
    }
    Queue::fake([DeleteErasedFilesJob::class]);
    $request = ErasureFixtures::due($this->clock, $this->person);
    app()->forgetScopedInstances();
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    $began = hrtime(true);
    app(RunDeletion::class)->handle($request->id);
    $erased = (hrtime(true) - $began) / 1e9;
    $ofRun = $queries;
    $began = hrtime(true);
    foreach (Queue::pushed(DeleteErasedFilesJob::class) as $job) {
        app()->call([$job, 'handle']);
    }
    $files = (hrtime(true) - $began) / 1e9;

    fwrite(STDERR, sprintf("\n  one deletion, 100 papers of two pages: RunDeletion %.2f s (%d queries), the files %.2f s in %d jobs, together %.2f s\n",
        $erased, $ofRun, $files, Queue::pushed(DeleteErasedFilesJob::class)->count(), $erased + $files));
    // The plan wants an average below 3.5 seconds on the worker; this limit only catches a run that has become many times slower.
    expect($request->refresh()->status)->toBe('done')
        ->and(verLive($this->person))->toBe([])
        ->and($erased + $files)->toBeLessThan(20);
});
