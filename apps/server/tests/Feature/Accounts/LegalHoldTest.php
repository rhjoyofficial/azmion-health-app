<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Jobs\EraseDuePersonJob;
use App\Modules\Accounts\Jobs\PruneExportsJob;
use App\Modules\Accounts\Jobs\PurgePhoneMoveEvidenceJob;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PhoneChangeEvidence;
use App\Modules\Accounts\Support\LegalHolds;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decision 34 (review R19): legal holds. LegalHolds::blocks() is the one reader: true when a live hold names the
 * person or any consult of that person. Five callers ask it before they destroy something, and each has a negative test,
 * for both kinds of hold: PurgePhoneMoveEvidenceJob, PruneExportsJob and RunDeletion here; AcceptDeletion in
 * AcceptDeletionTest (part F1); the own-account merge in OwnAccountMergeTest (it comes with that merge).
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

afterEach(function (): void {
    RightsFixtures::cleanFiles();
});

it('blocks nothing for a person without a hold', function (): void {
    $person = Person::factory()->create();

    expect(app(LegalHolds::class)->blocks($person->id))->toBeFalse();
});

it('blocks a person under a live hold, and no longer once the hold is released', function (): void {
    $person = Person::factory()->create();
    $admin = User::factory()->kind('staff')->create();
    $hold = LegalHold::factory()->create(['person_id' => $person->id, 'placed_by' => $admin->id]);

    expect(app(LegalHolds::class)->blocks($person->id))->toBeTrue();

    $hold->forceFill(['released_by' => $admin->id, 'released_at' => CarbonImmutable::now(), 'release_reason' => 'The court order was lifted'])->save();

    expect(app(LegalHolds::class)->blocks($person->id))->toBeFalse();
});

it('blocks a person when a live hold names one of their consults, and not another person', function (): void {
    $consult = Consult::factory()->create();
    $other = Person::factory()->create();
    LegalHold::factory()->onConsult($consult->id)->create();

    expect(app(LegalHolds::class)->blocks((string) $consult->person_id))->toBeTrue()
        ->and(app(LegalHolds::class)->blocks($other->id))->toBeFalse();
});

it('gives lists the same answer as one question about one person (plan-WP-18 decision 53)', function (): void {
    $free = Person::factory()->create();
    $held = Person::factory()->create();
    LegalHold::factory()->create(['person_id' => $held->id]);
    $consult = Consult::factory()->create();
    LegalHold::factory()->onConsult($consult->id)->create();
    $released = Person::factory()->create();
    $hold = LegalHold::factory()->create(['person_id' => $released->id]);
    $hold->forceFill(['released_by' => $hold->placed_by, 'released_at' => CarbonImmutable::now(), 'release_reason' => 'The court order was lifted'])->save();
    $people = [$free->id, $held->id, (string) $consult->person_id, $released->id];

    $listed = DB::table('persons')->whereIn('id', $people)->whereRaw(LegalHolds::sql('persons.id'))->pluck('id')->all();

    expect($listed)->toEqualCanonicalizing([$held->id, (string) $consult->person_id])
        ->and(array_values(array_filter($people, app(LegalHolds::class)->blocks(...))))->toEqualCanonicalizing($listed);
});

it('makes a valid hold with its factory (a person hold by default, a reason of at least 20 characters)', function (): void {
    $hold = LegalHold::factory()->create();

    expect($hold->person_id)->not->toBeNull()
        ->and($hold->consult_id)->toBeNull()
        ->and(mb_strlen($hold->reason))->toBeGreaterThanOrEqual(20)
        ->and($hold->released_at)->toBeNull();
});

it('lets no caller destroy anything of a person under a live hold, and lets it again after the release', function (string $on, Closure $arrange): void {
    [$user, $person] = PeopleFixtures::patient();
    /** @var array{0: Closure(): mixed, 1: Closure(): bool} $caller */
    $caller = $arrange($this->clock, $user, $person);
    [$run, $gone] = $caller;
    $hold = $on === 'person'
        ? LegalHold::factory()->create(['person_id' => $person->id])
        : LegalHold::factory()->onConsult(Consult::factory()->create(['booking_id' => Booking::factory()->create(['person_id' => $person->id, 'status' => 'completed'])->id])->id)->create();

    $run();
    expect($gone())->toBeFalse()->and(DB::table('deletion_logs')->count())->toBe(0);

    $hold->forceFill(['released_by' => $hold->placed_by, 'released_at' => now(), 'release_reason' => 'The court order was lifted'])->save();
    DB::table('data_rights_requests')->update(['stopped_at' => null, 'stopped_by' => null]);
    $run();
    expect($gone())->toBeTrue();
})->with(['person', 'consult'])->with([
    'the end of a deletion' => [function ($clock, User $user, Person $person): array {
        DeletionFixtures::everythingIsBuilt();
        $request = ErasureFixtures::due($clock, $person);

        return [fn () => app()->call([new EraseDuePersonJob($request->id), 'handle']), fn (): bool => $person->refresh()->erased_at !== null];
    }],
    'the prune of exports' => [function ($clock, User $user, Person $person): array {
        [, $export] = RightsFixtures::export($user, $person);
        $clock->advance('60 days');

        return [fn () => app()->call([new PruneExportsJob, 'handle']), fn (): bool => StoredFile::query()->findOrFail($export->file_id)->isDeleted()];
    }],
    'the purge of the ID photos of a number move' => [function ($clock, User $user, Person $person): array {
        MoveFixtures::request($user)->forceFill(['status' => 'rejected', 'new_phone_enc' => null])->save();
        $clock->advance((app(SettingsService::class)->int('accounts.phone_move_evidence_days') + 1).' days');

        return [fn () => app()->call([new PurgePhoneMoveEvidenceJob, 'handle']), fn (): bool => PhoneChangeEvidence::query()->doesntExist()];
    }],
]);

it('is asked by the callers the plan names and by no destruction that is not on the list', function (): void {
    $askers = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getFilename() !== 'LegalHolds.php' && preg_match('/LegalHolds \$\w+|LegalHolds::class/', (string) file_get_contents((string) $file)) === 1) {
            $askers[] = $file->getBasename('.php');
        }
    }
    sort($askers);

    // DeletionChecks: AcceptDeletion, the last notice and RunDeletion. ErasedRecord: once more, before the first row goes.
    // ErasureHold (WP-11): before an application, or the working data of a doctor who left, goes; the hold may be on a patient
    // with the same number.
    // OwnAccountRefusals: before the profile of the sign-up becomes a tombstone (AcceptOwnAccountMove).
    // MayDestroy: every path of the vault that destroys something (plan-WP-18 decision 53).
    // DeleteOldRecording: before the files of a recording go, at the end of its years (plan-WP-16 decision 29).
    // EndOldAiWordsJob: before the text of a call and the words of the AI go, at the end of their years (plan-WP-20 decision 23).
    // EraseAgain: before somebody is erased a second time, after a restore from a copy (plan-WP-25 decision 14).
    // The end of a health record asks through HeldPeople, in the list and under the lock (plan-WP-25, HealthRecordEndsTest).
    // The others count or show holds and destroy nothing.
    expect($askers)->toBe([
        'DeleteOldRecording', 'DeletionChecks', 'EndOldAiWordsJob', 'EraseAgain', 'ErasedRecord', 'ErasureHold', 'ForgetInvitedNumbersJob',
        // Ends an incident after its years (plan-WP-24, 024015).
        'IncidentRetentionDoor', 'LegalHoldController', 'MayDestroy', 'OwnAccountRefusals', 'PruneExportsJob', 'PurgePhoneMoveEvidenceJob', 'ReleaseLegalHold',
        // Ends a conversation, a complaint or a message of the contact page after its years (plan-WP-15 decision 40).
        'SupportRetentionDoor',
    ]);
});
