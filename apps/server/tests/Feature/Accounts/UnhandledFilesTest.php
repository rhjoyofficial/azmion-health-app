<?php

declare(strict_types=1);

use App\Core\DataRights\PersonDataRegistry;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\DeletionChecks;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * The files of a person that no built part deletes (plan-WP-18, "Step 0: for the lead", point 2). Once the Vault deletes its
 * own files, the row `files.owner_person_id` of the person-data map says "built" and refuses nothing any more; a file of the
 * person in another bucket would then be left behind in silence. DeletionFixtures::everythingIsBuilt() is that later day.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::staff(['ADM'], 'Admin One');
    [$this->user, $this->person] = PeopleFixtures::patient();
});

afterEach(function (): void {
    RightsFixtures::cleanFiles();
});

/** What the accept says about a deletion request of this person: [refusal, blockers], or null when it may go on. */
function uhfAccept(Person $person): ?array
{
    app()->forgetScopedInstances();
    $request = DeletionFixtures::asked($person, test()->user);
    $stop = DB::transaction(fn () => app(DeletionChecks::class)->atAccept($request, test()->admin));
    $request->forceFill(['status' => 'cancelled'])->save();

    return $stop === null ? null : [$stop->refusal, $stop->blockers];
}

it('refuses the accept for a live file in a bucket no built part deletes, before and after the vault is built', function (string $bucket, bool $vaultIsBuilt): void {
    if ($vaultIsBuilt) {
        DeletionFixtures::everythingIsBuilt();
    }
    expect(uhfAccept($this->person))->toBeNull();
    $file = ErasureFixtures::file($this->person, $bucket);

    // One word, also while the map says it too.
    expect(uhfAccept($this->person))->toBe(['erasure_blocked', ['unhandled_files']])
        ->and(app(PersonDataRegistry::class)->blockersFor($this->person->id))->toBe(['unhandled_files']);

    DB::table('files')->where('id', $file)->update(['deleted_at' => $this->clock->now()]);
    expect(uhfAccept($this->person))->toBeNull();
})->with(['clinical-docs', 'staging', 'public-media', 'recordings'])->with(['today' => [false], 'when the vault is built' => [true]]);

it('says nothing about the files a built part deletes, nor about a file of somebody else', function (): void {
    DeletionFixtures::everythingIsBuilt();
    ErasureFixtures::file($this->person, 'vault');
    ErasureFixtures::file($this->person, 'exports');
    ErasureFixtures::file(PeopleFixtures::patient('Other One')[1], 'clinical-docs');
    ErasureFixtures::file(null, 'clinical-docs');

    expect(app(PersonDataRegistry::class)->blockersFor($this->person->id))->toBe([])
        ->and(uhfAccept($this->person))->toBeNull();
});

it('leaves the files of the vault to the map while the map says that nobody deletes them', function (): void {
    DeletionFixtures::everythingIsBuilt('files.owner_person_id');
    ErasureFixtures::file($this->person, 'vault');

    expect(app(PersonDataRegistry::class)->blockersFor($this->person->id))->toBe([])
        ->and(uhfAccept($this->person))->toBe(['erasure_blocked', ['unhandled_files']]);
});

it('stops the erasure itself for a file that came after the accept', function (): void {
    DeletionFixtures::everythingIsBuilt();
    $request = ErasureFixtures::due($this->clock, $this->person);
    ErasureFixtures::file($this->person, 'clinical-docs');

    ErasureFixtures::run($request);

    expect($request->refresh()->stopped_by)->toBe('unhandled_files')
        ->and($this->person->refresh()->erased_at)->toBeNull();
});
