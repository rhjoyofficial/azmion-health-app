<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataMap;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\DataRights\PersonDataSection;
use App\Core\Files\Models\StoredFile;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\NotificationLink;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Actions\DataRights\EraseAccount;
use App\Modules\Accounts\Actions\DataRights\EraseDependant;
use App\Modules\Accounts\Actions\Family\TransferHolder;
use App\Modules\Accounts\Jobs\DeleteErasedFilesJob;
use App\Modules\Accounts\Jobs\PurgePhoneMoveEvidenceJob;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountNotices;
use App\Modules\Accounts\Support\FamilyNames;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Foundation\Actions\RaiseFraudSignal;
use Database\Seeders\Admin\AreaSeeder;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decision 33 (RT-11, spec/03 9.3): what an erasure deletes, empties and keeps, table by table. Everything goes
 * through RunDeletion, the one door, so the locks and the checks the database makes at commit are part of every case. When
 * and whether it may run is DeletionDueTest.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    DeletionFixtures::everythingIsBuilt();
});

afterEach(function (): void {
    RightsFixtures::cleanFiles();
});

/** What a `_enc` column holds, opened; a value a fixture wrote in plain as it is. */
function eraseOpen(string $value): string
{
    try {
        return Crypt::decryptString($value);
    } catch (DecryptException) {
        return $value;
    }
}

/** @return array<string, mixed> */
function eraseRow(string $table, string $id): array
{
    return (array) DB::table($table)->where('id', $id)->first();
}

// ---- the person and the login ----

it('leaves a person as a tombstone: the name, the birth date, the place and the blood group are gone, the row stays', function (): void {
    [, $person] = PeopleFixtures::patient('Rahima Begum');
    $this->seed(AreaSeeder::class);
    $upazila = DB::table('areas')->where('level', 'upazila')->value('id');
    DB::table('persons')->where('id', $person->id)->update(['blood_group' => 'B+', 'upazila_id' => $upazila]);

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    $row = eraseRow('persons', $person->id);
    expect($row['display_name'])->toBe('Erased person')
        ->and([$row['birth_date'], $row['upazila_id'], $row['blood_group']])->toBe([null, null, null])
        ->and($row['erased_at'])->not->toBeNull()
        ->and($row['user_id'])->toBe($person->user_id)
        ->and(ErasureFixtures::log($person)['persons tombstoned'])->toBe(1);
});

it('leaves the login in the one shape of TombstoneLogin, column by column', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $before = eraseRow('users', $user->id);

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    $row = eraseRow('users', $user->id);
    $changed = array_keys(array_filter($row, fn (mixed $value, string $column): bool => ! is_resource($value) && ! is_resource($before[$column]) && $value !== $before[$column], ARRAY_FILTER_USE_BOTH));
    expect($row['status'])->toBe('erased')
        ->and([$row['phone_enc'], $row['phone_hash'], $row['frozen_phone_hash'], $row['email'], $row['pin_hash']])->toBe([null, null, null, null, null])
        ->and($row['erased_at'])->not->toBeNull()
        ->and($row['closed_at'])->not->toBeNull()
        ->and((bool) $row['two_factor_required'])->toBeTrue()
        ->and(array_diff($changed, ['status', 'phone_enc', 'phone_hash', 'email', 'pin_hash', 'erased_at', 'closed_at', 'two_factor_required', 'updated_at', 'row_version', 'version']))->toBe([])
        ->and(DB::table('user_roles')->where('user_id', $user->id)->whereNull('revoked_at')->count())->toBe(0);
});

it('closes the request with the outcome for staff, in which nothing of the person stands', function (): void {
    ['person' => $person, 'phone' => $phone] = ErasureFixtures::everywhere();

    $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $person, to: null, row: ['details_enc' => 'Please delete Rahima Begum']));

    expect($request->status)->toBe('done')
        ->and($request->closed_at?->equalTo($this->clock->now()))->toBeTrue()
        ->and($request->details_enc)->toBeNull()
        ->and($request->outcome_enc)->toContain('person_identities: 1 deleted')
        ->and($request->outcome_enc)->toContain('consent_records: ')
        ->and($request->outcome_enc)->not->toContain('Rahima')
        ->and($request->outcome_enc)->not->toContain(substr($phone, -4));
});

// ---- the record ----

it('deletes what the person or the family wrote and keeps what a doctor recorded', function (): void {
    ['person' => $person, 'heirPerson' => $other] = ErasureFixtures::everywhere();

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    expect(DB::table('person_identities')->where('person_id', $person->id)->count())->toBe(0)
        ->and(DB::table('person_allergies')->where('person_id', $person->id)->pluck('substance')->all())->toBe(['Aspirin'])
        ->and(DB::table('person_conditions')->where('person_id', $person->id)->count())->toBe(1)
        ->and(DB::table('privacy_rules')->where('person_id', $person->id)->count())->toBe(0)
        // The choice of somebody else, which points at the tombstoned login.
        ->and(DB::table('privacy_rules')->where('person_id', $other->id)->count())->toBe(1);
});

it('keeps every consent record as it is, the proof of what was agreed', function (): void {
    [, $person] = PeopleFixtures::patient();
    $before = DB::table('consent_records')->where('person_id', $person->id)->orderBy('id')->get()->toJson();

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    expect($before)->not->toBe('[]')
        ->and(DB::table('consent_records')->where('person_id', $person->id)->orderBy('id')->get()->toJson())->toBe($before);
});

// ---- the family ----

it('hands the family over before it leaves, to the adult who manages it, under the name of the new holder', function (): void {
    ['user' => $user, 'person' => $person, 'heir' => $heir, 'heirPerson' => $heirPerson, 'group' => $group, 'child' => $child] = ErasureFixtures::everywhere();

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    $group->refresh();
    $own = FamilyMember::query()->where('person_id', $person->id)->sole();
    expect($group->holder_user_id)->toBe($heir->id)
        ->and($group->name)->toBe("Karim's family")
        ->and(FamilyMember::query()->where('person_id', $heirPerson->id)->sole()->member_role)->toBe('holder')
        ->and($own->left_at)->not->toBeNull()
        ->and(FamilyMember::query()->where('person_id', $child->id)->sole()->left_at)->toBeNull()
        ->and(PeopleFixtures::notice('accounts.holder_transferred')->user_id)->toBe($heir->id)
        ->and(PeopleFixtures::notice('accounts.holder_transferred')->body_enc)->toContain("Karim's family")
        ->and(DB::table('user_roles')->where('user_id', $user->id)->whereNull('revoked_at')->count())->toBe(0);
});

it('tells no one the name when it leaves a family', function (): void {
    ['person' => $person, 'heir' => $heir] = ErasureFixtures::everywhere();

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    expect(AccessFixtures::notices($heir, 'accounts.family_member_left'))->toBe(0)
        ->and(Notification::query()->where('person_id', $person->id)->count())->toBe(0);
});

it('gives a family nobody is in any more the plain name', function (): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    $group = PeopleFixtures::group($person);
    $group->forceFill(['name' => 'Khan household'])->save();
    $sent = AccountInvitation::factory()->create(['family_group_id' => $group->id, 'invited_by' => $user->id]);

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    expect($group->refresh()->name)->toBeIn(['Family group', 'পরিবার গ্রুপ'])
        ->and($sent->refresh()->status)->toBe('cancelled')
        ->and(ErasureFixtures::log($person)['family_groups anonymised'])->toBe(1);
});

it('takes the first name out of a family they gave away or left long ago', function (): void {
    [, $person] = PeopleFixtures::patient('Rahima Begum');
    [$holder, $holderPerson] = PeopleFixtures::patient('Karim Ali');
    DB::table('users')->where('id', $holder->id)->update(['locale' => 'en']);
    $group = PeopleFixtures::group($holderPerson);
    $group->forceFill(['name' => "Rahima's family"])->save();
    PeopleFixtures::adult($group, $person)->forceFill(['left_at' => now()])->save();
    $other = PeopleFixtures::group(PeopleFixtures::patient('Salma')[1]);
    $other->forceFill(['name' => "Rahima's family"])->save();

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    expect($group->refresh()->name)->toBe("Karim's family")
        ->and($other->refresh()->name)->toBe("Rahima's family");
});

// ---- caregivers and shares, both directions ----

it('ends every caregiver link and every grant in both directions, and the role that came with them', function (): void {
    ['user' => $user, 'person' => $person, 'nurse' => $nurse, 'heir' => $heir] = ErasureFixtures::everywhere();
    $live = fn (): int => DB::table('access_grants')->whereNull('revoked_at')->where(fn ($side) => $side->where('person_id', $person->id)->orWhere('grantee_id', $user->id))->count();
    $before = $live();
    PeopleFixtures::share(Person::query()->where('user_id', $heir->id)->sole(), $nurse, ['bookings']);

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    expect($before)->toBeGreaterThan(8)
        ->and($live())->toBe(0)
        ->and(DB::table('caregiver_links')->where(fn ($side) => $side->where('person_id', $person->id)->orWhere('caregiver_user_id', $user->id))->pluck('status')->unique()->all())->toBe(['revoked'])
        ->and(DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_id', $nurse->id)->where('code', 'CG')->whereNull('revoked_at')->count())->toBe(0)
        // Between two others nothing changes.
        ->and(DB::table('access_grants')->where('grantee_id', $nurse->id)->whereNull('revoked_at')->count())->toBe(1);
});

// ---- the case list (R20) ----

it('ends the other open requests with an outcome and empties what the person and staff wrote in every earlier one', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $open = DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $user->id, 'type' => 'correction', 'details_enc' => 'My name is Rahima']);
    $done = DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $user->id, 'type' => 'correction', 'status' => 'in_progress', 'details_enc' => 'Rahima, not Rohima']);
    $done->forceFill(['status' => 'done', 'outcome_enc' => 'The name is Rahima Begum now'])->save();

    $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    expect($open->refresh()->status)->toBe('cancelled')
        ->and($open->outcome_enc)->toBe('account deleted')
        ->and($open->details_enc)->toBeNull()
        ->and($done->refresh()->status)->toBe('done')
        ->and($done->details_enc)->toBeNull()
        ->and($done->outcome_enc)->toBeNull()
        ->and($request->outcome_enc)->not->toBeNull()
        ->and(ErasureFixtures::log($person)['data_rights_requests anonymised'])->toBe(2);
});

it('closes every export and hands each file that is still there to the job of the files, 100 at a time', function (): void {
    Queue::fake([DeleteErasedFilesJob::class]);
    [$user, $person] = PeopleFixtures::patient();
    $files = array_map(fn (): string => ErasureFixtures::file($person), range(1, 101));
    $ready = ErasureFixtures::exportJob($person, $user, 'ready', $files[0]);
    DB::table('files')->where('id', $files[1])->update(['deleted_at' => now()]);
    $strange = ErasureFixtures::file(PeopleFixtures::patient('Other')[1]);
    $request = ErasureFixtures::due($this->clock, $person);
    $more = ErasureFixtures::file($person);

    ErasureFixtures::run($request);

    $handed = Queue::pushed(DeleteErasedFilesJob::class);
    $ids = $handed->flatMap(fn (DeleteErasedFilesJob $job): array => $job->fileIds)->sort()->values()->all();
    $run = DB::table('deletion_logs')->where('person_id', $person->id)->distinct()->pluck('job_run_id')->all();
    expect($handed->map(fn (DeleteErasedFilesJob $job): int => count($job->fileIds))->all())->toBe([100, 1])
        ->and($ids)->toBe(collect([...array_diff($files, [$files[1]]), $more])->sort()->values()->all())
        ->and($ids)->not->toContain($strange)
        ->and($handed->map(fn (DeleteErasedFilesJob $job): string => $job->requestId)->unique()->all())->toBe([$request->id])
        ->and($run)->toBe([$handed->first()->jobRunId])
        ->and(DB::table('export_jobs')->where('id', $ready)->value('status'))->toBe('expired');
});

it('deletes the invitations they got and those about them, and only takes back what they sent', function (): void {
    ['user' => $user, 'person' => $person, 'group' => $group] = ErasureFixtures::everywhere();
    $sent = AccountInvitation::query()->where('invited_by', $user->id)->where('kind', 'family_adult')->sole();
    $strange = AccountInvitation::factory()->create();

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    expect(AccountInvitation::query()->orderBy('id')->pluck('id')->all())->toBe([$sent->id, $strange->id])
        ->and($sent->refresh()->status)->toBe('cancelled')
        ->and($strange->refresh()->status)->toBe('pending')
        ->and(ErasureFixtures::log($person)['account_invitations deleted'])->toBe(3);
});

it('takes the ID photos of their number moves, and keeps of the moves only a completed one the reuse block still needs', function (): void {
    Queue::fake([DeleteErasedFilesJob::class]);
    ['user' => $user, 'person' => $person] = ErasureFixtures::everywhere();
    $photo = (string) DB::table('phone_change_evidence')->value('file_id');

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    $left = DB::table('phone_change_requests')->where('user_id', $user->id)->get();
    expect($left)->toHaveCount(1)
        ->and($left[0]->status)->toBe('completed')
        ->and($left[0]->new_phone_enc)->toBeNull()
        ->and($left[0]->check_note)->toBeNull()
        // The row lets go of its request and waits for the job that deletes it together with the photo.
        ->and(DB::table('phone_change_evidence')->get(['request_id', 'file_id'])->map(fn (object $row): array => (array) $row)->all())->toBe([['request_id' => null, 'file_id' => $photo]])
        ->and(Queue::pushed(DeleteErasedFilesJob::class)->sole()->fileIds)->toBe([$photo]);
});

it('deletes the answers kept for a repeated call, which can hold their data', function (): void {
    ['user' => $user, 'person' => $person] = ErasureFixtures::everywhere();

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    expect(DB::table('idempotency_keys')->where('user_id', $user->id)->count())->toBe(0);
});

// ---- names in the notices of other people (finding L11 of RW8A-SEC) ----

it('takes the notices of other people that name the erased person, and no others', function (): void {
    ['user' => $user, 'person' => $person, 'heir' => $heir, 'abdul' => $abdul, 'abdulPerson' => $abdulPerson, 'care' => $care, 'nurse' => $nurse] = ErasureFixtures::everywhere();
    $tell = function (User $to, string $key, array $values, ?string $about = null, ?string $link = null): string {
        AccountNotices::sendAfterCommit($to, $key, $values, $link === null ? null : new NotificationLink('caregiver_link', $link), $about);

        return (string) Notification::query()->where('user_id', $to->id)->where('template_key', $key)->latest('id')->value('id');
    };
    $gone = [
        // By the link, also under a name they had before.
        $tell($abdul, 'accounts.caregiver_link_active', ['caregiver' => 'Rahima Khatun', 'name' => 'Abdul Mia'], $abdulPerson->id, $care),
        $tell($abdul, 'accounts.caregiver_link_ended', ['caregiver' => 'Rahima Begum', 'name' => 'Abdul Mia'], $abdulPerson->id),
        $tell($heir, 'accounts.holder_transferred', ['family' => "Rahima's family"]),
        $tell($heir, 'accounts.family_member_removed', ['family' => 'Rahima-এর পরিবার']),
        // Their own, and about them.
        $tell($user, 'accounts.caregiver_link_active', ['caregiver' => 'Nasrin Akter', 'name' => 'Rahima Begum'], $person->id),
    ];
    $stay = [
        $tell($abdul, 'accounts.caregiver_link_ended', ['caregiver' => 'Nasrin Akter', 'name' => 'Abdul Mia'], $abdulPerson->id),
        $tell($heir, 'accounts.family_member_removed', ['family' => 'Khan household']),
        // A namesake in a family this person was never in.
        $tell($nurse, 'accounts.holder_transferred', ['family' => "Rahima's family"]),
    ];

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    expect(Notification::query()->whereIn('id', $gone)->count())->toBe(0)
        ->and(Notification::query()->whereIn('id', $stay)->count())->toBe(3)
        ->and(DB::table('deletion_logs')->where('data_type', 'notifications')->whereIn('record_id', $gone)->count())->toBe(5);
});

it('takes the name out of a family they once held although the name was corrected since, and of the notices about it', function (): void {
    [, $person] = PeopleFixtures::patient('Rahima Begum');
    [$holder, $holderPerson] = PeopleFixtures::patient('Karim Ali');
    [$sister, $sisterPerson] = PeopleFixtures::patient('Salma Khatun');
    DB::table('users')->where('id', $holder->id)->update(['locale' => 'en']);
    // Rahima made it, gave it to Karim, and is called Rina now.
    $made = PeopleFixtures::group($holderPerson);
    $made->forceFill(['name' => "Rahima's family"])->save();
    PeopleFixtures::adult($made, $person)->forceFill(['joined_at' => $made->created_at->subDay()])->save();
    PeopleFixtures::adult($made, $sisterPerson);
    // She was only a guest here: a name that is not hers stays as it is.
    $guest = PeopleFixtures::group($sisterPerson);
    $guest->forceFill(['name' => "Khan's family"])->save();
    PeopleFixtures::adult($guest, $person);
    $person->forceFill(['display_name' => 'Rina Begum'])->save();
    $tell = function (User $to, string $key, string $family): string {
        AccountNotices::sendAfterCommit($to, $key, ['family' => $family]);

        return (string) Notification::query()->where('user_id', $to->id)->where('template_key', $key)->latest('id')->value('id');
    };
    $gone = [$tell($holder, 'accounts.holder_transferred', "Rahima's family"), $tell($sister, 'accounts.family_member_removed', 'Rahima-এর পরিবার')];
    // A name somebody typed stays, and so does the one the family has from Karim, who holds it now.
    $stays = [$tell($holder, 'accounts.family_member_removed', 'Khan household'), $tell($sister, 'accounts.holder_transferred', "Karim's family")];

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    expect($made->refresh()->name)->toBe("Karim's family")
        ->and($guest->refresh()->name)->toBe("Khan's family")
        ->and(Notification::query()->whereIn('id', $gone)->count())->toBe(0)
        ->and(Notification::query()->whereIn('id', $stays)->count())->toBe(2);
});

it('knows from the trail that they held a family somebody else had made', function (): void {
    DeletionFixtures::steppedUp();
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    [$holder, $holderPerson] = PeopleFixtures::patient('Karim Ali');
    DB::table('users')->whereIn('id', [$user->id, $holder->id])->update(['locale' => 'en']);
    $group = PeopleFixtures::group($holderPerson);
    PeopleFixtures::adult($group, $person);
    // Karim gives it to Rahima, who names it, and she gives it back.
    app(TransferHolder::class)->handle($holder, $group->id, FamilyMember::query()->where('person_id', $person->id)->sole()->id);
    $group->refresh()->forceFill(['name' => "Rahima's family"])->save();
    app(TransferHolder::class)->handle($user->refresh(), $group->id, FamilyMember::query()->where('person_id', $holderPerson->id)->sole()->id);
    $person->forceFill(['display_name' => 'Rina Begum'])->save();

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    expect($group->refresh()->name)->toBe("Karim's family");
});

it('takes a name only as a whole word, in Bangla too', function (string $name, string $text, bool $named): void {
    expect(FamilyNames::mentions($text, FamilyNames::namesOf($name)))->toBe($named);
})->with([
    'a part of another name' => ['Ali', 'Alim Khan household', false],
    'the end of another name' => ['Ali', 'The Wali family', false],
    'the word itself' => ['Ali', 'The family of Ali.', true],
    'with an apostrophe' => ['Ali', "Ali's family", true],
    'a Bangla name with a longer one' => ['আলি', 'আলিম খানের পরিবার', false],
    'a vowel sign after it' => ['রহিম', 'রহিমা বেগমের পরিবার', false],
    'a hasanta after it' => ['রহম', 'রহম্ন পরিবার', false],
    'a Bangla word itself' => ['রহিমা', 'রহিমা-এর পরিবার', true],
    'between quotation marks' => ['রহিমা', 'আপনি এখন "রহিমা" পরিবারের প্রধান', true],
    'the made-up name of a family' => ['Rahima Begum', "You are now the holder of \"Rahima's family\".", true],
    'signs that mean something to a pattern' => ['A. (B)', 'The A. (B) house', true],
]);

it('leaves the name a family chose itself when a child is erased whose short name is a part of it', function (): void {
    [$holder, , $group, $child] = RightsFixtures::family('Karim Ali', 'Ali');
    $group->forceFill(['name' => 'Alim Khan household'])->save();

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $child, $holder));

    expect($group->refresh()->name)->toBe('Alim Khan household');
});

it('leaves the name and the number of the erased person readable nowhere in M01, M02 and the notices', function (): void {
    ['person' => $person, 'phone' => $phone] = ErasureFixtures::everywhere();
    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    $found = [];
    foreach (DB::select("SELECT table_name AS t, column_name AS c FROM information_schema.columns JOIN information_schema.tables USING (table_schema, table_name)
        WHERE table_schema = current_schema() AND table_type = 'BASE TABLE' AND data_type IN ('text', 'character varying', 'jsonb') AND column_name NOT LIKE '%\\_enc'") as $column) {
        if (DB::table($column->t)->whereRaw("\"{$column->c}\"::text LIKE '%Rahima%'")->exists()) {
            $found[] = "{$column->t}.{$column->c}";
        }
    }
    $sealed = [];
    foreach (DB::select("SELECT table_name AS t, column_name AS c FROM information_schema.columns JOIN information_schema.tables USING (table_schema, table_name)
        WHERE table_schema = current_schema() AND table_type = 'BASE TABLE' AND data_type = 'text' AND column_name LIKE '%\\_enc'") as $column) {
        foreach (DB::table($column->t)->whereNotNull($column->c)->pluck($column->c) as $value) {
            $plain = eraseOpen((string) $value);
            if (str_contains($plain, 'Rahima') || str_contains($plain, substr($phone, -10))) {
                $sealed[] = "{$column->t}.{$column->c}";
            }
        }
    }

    expect($found)->toBe([])->and($sealed)->toBe([]);
});

// ---- the deletion log ----

it('writes one log row a record with the values of the run, and none for what it kept', function (): void {
    ['user' => $user, 'person' => $person] = ErasureFixtures::everywhere();
    $request = ErasureFixtures::due($this->clock, $person);
    $identity = (string) DB::table('person_identities')->where('person_id', $person->id)->value('id');

    ErasureFixtures::run($request);

    $rows = DB::table('deletion_logs')->where('trigger', 'data_rights')->where('data_type', '<>', 'files')->get();
    expect($rows->pluck('person_id')->unique()->all())->toBe([$person->id])
        ->and($rows->pluck('rule_key')->unique()->all())->toBe(['data_rights.deletion_request'])
        ->and($rows->pluck('rule_value')->unique()->all())->toBe([$request->id])
        ->and($rows->pluck('job_run_id')->unique())->toHaveCount(1)
        ->and($rows->pluck('files_deleted')->unique()->all())->toBe([0])
        ->and($rows->where('data_type', 'person_identities')->pluck('record_id')->all())->toBe([$identity])
        ->and($rows->where('method', 'tombstoned')->pluck('record_id', 'data_type')->sortKeys()->all())->toBe(['persons' => $person->id, 'users' => $user->id])
        ->and($rows->pluck('data_type')->intersect(['consent_records', 'access_grants', 'caregiver_links', 'family_members', 'auth_events', 'access_logs'])->all())->toBe([]);
});

it('writes in the audit that it happened, with ids and times and no name', function (): void {
    [, $person] = PeopleFixtures::patient('Rahima Begum');
    $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    $row = AccessFixtures::audits('deletion.erased')[0];
    expect($row->subject_id)->toBe($request->id)
        ->and(json_decode((string) $row->after, true)['person_id'])->toBe($person->id)
        ->and($row->before.$row->after.$row->reason)->not->toContain('Rahima');
});

// ---- the row report against the live schema ----

/** Tables with a column that looks personal and that hold nothing of a patient, or only through a parent a later part erases. */
const ERASE_ELSEWHERE = [
    // Rows of a parent that is mapped: while the parent's work package has not built its part, a person with a row there is not erased.
    'ai_chat_messages' => 'ai_chat_sessions', 'ai_draft_diffs' => 'ai_drafts', 'ai_draft_items' => 'ai_drafts', 'ai_live_prompts' => 'consults', 'complaint_events' => 'complaints', 'complaint_statements' => 'complaints', 'consult_notes' => 'consults',
    'critical_alerts' => 'consults', 'incident_events' => 'incidents', 'intake_forms' => 'bookings', 'payment_events' => 'checkouts', 'payments' => 'checkouts', 'prescription_tests' => 'prescriptions',
    'prescription_change_watch' => 'prescriptions', 'prescription_private_warnings' => 'prescriptions', 'prescription_starts' => 'prescriptions',
    'prescription_versions' => 'prescriptions', 'prescription_warnings' => 'prescriptions', 'quality_reviews' => 'consults', 'service_order_events' => 'service_orders', 'transcript_segments' => 'consults',
    'bionic_customers' => 'bionic_links',
    // No patient: a text, a product, a company, a role of staff, or a queue of the framework.
    'consent_documents' => null, 'corporate_accounts' => null, 'doctor_templates' => null, 'failed_jobs' => null, 'hospitals' => null,
    // What a medicine holds, its other names and groups, and which of our people decided about it.
    'ingredient_decisions' => null, 'ingredient_groups' => null, 'ingredient_names' => null, 'ingredients' => null, 'job_batches' => null, 'jobs' => null,
    // failed_jobs: the payloads are encrypted, and `queue:prune-failed` empties it after 30 days (routes/console.php).
    // Who sent a film and who promised for it: a doctor or a member of staff, never a patient (the list of actors in person-data-map.php).
    'health_video_statements' => null, 'health_video_uploads' => null,
    // Which admin and which of our own alarm phones the watch told (plan-WP-26, 26g).
    'service_alarm_notices' => null,
    // The account of a doctor that a payout went to, never one of a patient (WP-13c wipes it).
    'payout_items' => null,
    'ledger_accounts' => null, 'medicine_rules' => null, 'medicines' => null, 'notification_templates' => null, 'partners' => null, 'rule_set_contributors' => null, 'token_earn_rules' => null,
];

/**
 * Every table of the live schema that can hold something of a person and that neither the outcome names nor another work
 * package owns: by a foreign key to persons or users, or by a column whose name says so.
 *
 * @param  list<string>  $named  the tables the outcome names
 * @return list<string>
 */
function eraseUnruled(array $named): array
{
    $map = new PersonDataMap;
    $looks = array_map(fn (object $row): string => (string) $row->t, DB::select(<<<'SQL'
        SELECT DISTINCT c.relname AS t FROM pg_class c JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped
        WHERE c.relnamespace = current_schema()::regnamespace AND c.relkind IN ('r', 'p') AND NOT c.relispartition
          AND (a.attname ~ '(^|_)(person|user|patient)_id$|phone|_enc$|display_name|birth|email|(^|_)nid|address|(^|_)ip$|to_hash|to_masked|payload|full_name|_name$'
               OR a.attname IN ('name', 'body'))
        SQL));
    $actors = $map->actorReferences();
    $keys = array_map(fn (string $column): string => explode('.', $column)[0], array_filter($map->foreignKeys(), fn (string $column): bool => ! in_array($column, $actors, true)));
    // A row of another work package that is not built refuses every deletion of a person with data there (DeletionChecksTest).
    $owned = array_map(fn (string $column): string => explode('.', $column)[0],
        array_keys(array_filter($map->rows(), fn (array $row): bool => $row['owner_wp'] !== 'WP-08')));

    $tables = array_unique([...$looks, ...$keys]);
    sort($tables);

    return array_values(array_diff($tables, $named, $owned, array_keys(ERASE_ELSEWHERE)));
}

it('names in the outcome every table that holds something of a person, so that no table is erased or kept in silence', function (): void {
    ['person' => $person] = ErasureFixtures::everywhere();

    $named = array_keys(ErasureFixtures::outcome(ErasureFixtures::run(ErasureFixtures::due($this->clock, $person))));

    $mine = array_unique(array_map(fn (string $column): string => explode('.', $column)[0],
        array_keys(array_filter((new PersonDataMap)->rows(), fn (array $row): bool => $row['owner_wp'] === 'WP-08'))));
    expect(array_values(array_diff([...$mine, 'phone_change_evidence'], $named)))->toBe([])
        ->and(eraseUnruled($named))->toBe([]);
});

it('goes red for a table a later part adds without a rule, by its key or by the name of its column', function (): void {
    $named = array_unique(array_map(fn (string $column): string => explode('.', $column)[0], array_keys((new PersonDataMap)->rows())));
    DB::statement('CREATE TABLE erase_planted_key (id uuid PRIMARY KEY, about uuid REFERENCES persons (id))');
    DB::statement('CREATE TABLE erase_planted_name (id uuid PRIMARY KEY, guest_phone text)');

    expect(eraseUnruled($named))->toBe(['erase_planted_key', 'erase_planted_name']);
});

it('has no line too many in the list of tables without a patient, and each parent named there is mapped', function (): void {
    $tables = DB::table('information_schema.tables')->where('table_schema', DB::raw('current_schema()'))->pluck('table_name')->all();
    $mapped = array_unique(array_map(fn (string $column): string => explode('.', $column)[0], array_keys((new PersonDataMap)->rows())));

    expect(array_values(array_diff(array_keys(ERASE_ELSEWHERE), $tables)))->toBe([])
        ->and(array_values(array_diff(array_filter(ERASE_ELSEWHERE), $mapped)))->toBe([]);
});

it('says for every table it kept why, with the line of the plan that keeps it', function (): void {
    ['person' => $person] = ErasureFixtures::everywhere();

    $outcome = ErasureFixtures::outcome(ErasureFixtures::run(ErasureFixtures::due($this->clock, $person)));

    $kept = array_filter(array_merge(...array_values($outcome)), fn (string $line): bool => str_contains($line, ' kept'));
    expect(count($kept))->toBeGreaterThan(12);
    foreach ($kept as $line) {
        expect($line)->toMatch('/plan-WP-(08|12|13|14|15|16|17|18|19|21|22|24) decisions? \d+/');
    }
});

it('counts what it keeps by every column that leads to the person, and says so also when it is nothing', function (): void {
    [$holder, , , $child] = RightsFixtures::family('Karim Ali', 'Tuni');
    $trail = fn (?string $actor, ?string $for) => DB::statement("INSERT INTO audit_logs (id, occurred_at, actor_user_id, acting_for_person_id, action, subject_type, subject_id, row_hash)
        VALUES (uuidv7(), ?, ?, ?, 'profile.updated', 'persons', ?, decode(repeat('ab', 32), 'hex'))", [now()->toIso8601String(), $actor, $for, $child->id]);
    $trail($holder->id, $child->id);
    $before = DB::table('audit_logs')->where('acting_for_person_id', $child->id)->count();
    $outcome = ErasureFixtures::outcome(ErasureFixtures::run(ErasureFixtures::due($this->clock, $child, $holder)));
    expect($before)->toBeGreaterThan(0)
        ->and((int) $outcome['audit_logs'][0])->toBeGreaterThanOrEqual($before)
        ->and($outcome['access_logs'][0])->toStartWith('0 kept')
        ->and($outcome['legal_holds'][0])->toStartWith('0 kept')
        ->and($outcome['fraud_signals'][0])->toStartWith('0 kept');

    [$user, $person] = PeopleFixtures::patient();
    // They opened the record of somebody else, passed a limit once, and a hold lay on a consult of theirs.
    DB::table('access_logs')->insert(['occurred_at' => now(), 'user_id' => $user->id, 'role' => 'PAT', 'person_id' => $child->id, 'subject_type' => 'persons', 'subject_id' => $child->id, 'basis' => 'acting_for']);
    app(RaiseFraudSignal::class)->handle('other', 'users', $user->id, 50, ['kind' => 'nid_tries'], 4);
    $consult = Consult::factory()->create(['booking_id' => Booking::factory()->create(['person_id' => $person->id, 'status' => 'completed'])->id]);
    $hold = LegalHold::factory()->onConsult($consult->id)->create();
    $hold->forceFill(['released_by' => $hold->placed_by, 'released_at' => now(), 'release_reason' => 'The court order was lifted'])->save();
    $outcome = ErasureFixtures::outcome(ErasureFixtures::run(ErasureFixtures::due($this->clock, $person)));
    expect($outcome['access_logs'][0])->toStartWith('1 kept')
        ->and($outcome['legal_holds'][0])->toStartWith('1 kept')
        ->and($outcome['fraud_signals'][0])->toStartWith('1 kept')
        ->and($outcome['audit_logs'][0])->toContain('as typed');
});

/**
 * Text somebody typed, in the tables of WP-08: each column is emptied, goes with its row, or stays for a reason the outcome
 * gives (the reason of a message is a word of the program; the reasons of staff stay as typed). Of the bookings, the words the
 * office typed are emptied and the form stays with the health record; the other two reasons are words of the program.
 */
const ERASE_TYPED = [
    // WP-19: what the doctor or the office typed when the doctor could not come. It is emptied; what happened stays with the consult (BookingErasureTest).
    'booking_interventions' => ['reason'],
    'audit_logs' => ['reason'], 'booking_status_history' => ['reason'], 'bookings' => ['cancel_reason', 'refund_reason'], 'intake_forms' => ['answers_enc'],
    'data_rights_requests' => ['details_enc', 'outcome_enc'], 'family_groups' => ['name'], 'legal_holds' => ['reason', 'release_reason'],
    'message_logs' => ['body_enc', 'reason', 'to_enc'], 'notifications' => ['body_enc'], 'person_allergies' => ['reaction_enc', 'substance', 'substance_generic'], 'person_conditions' => ['text_enc'],
    'person_identities' => ['address_enc', 'nid_number_enc'], 'persons' => ['display_name'], 'phone_change_requests' => ['check_note', 'new_phone_enc'],
    'users' => ['email', 'phone_enc'],
    // WP-13: the answer of the office beside it goes too (RefundRequestDataTest); its name is no name this search knows.
    'refund_requests' => ['reason'],
    // WP-12: why the office changed a missed consult (BookingErasureTest).
    'no_show_records' => ['override_reason'],
    // WP-12c: why a doctor sent the patient on; it stays with the health record, like the form (ReferralDataRightsTest).
    'referrals' => ['reason_enc'],
    // What the office wrote about a payer (MoneyDataTest); the note of a refund lies inside its snapshot.
    'money_approvals' => ['reason'], 'money_differences' => ['note'], 'settlement_rows' => ['resolution_note'], 'patient_dues' => ['waive_reason'], 'payments' => ['hold_note'],
    // WP-15 decisions 40 and 43: a complaint and a conversation must be provable, so the words stay for their years, under a login without a
    // name. Of the contact page nobody knows whose the words are; they go after a year (SupportDataTest).
    'complaints' => ['description_enc', 'resolution_enc'], 'support_messages' => ['body_enc'], 'support_tasks' => ['outcome_note_enc'],
    'contact_messages' => ['body_enc', 'email_enc', 'name_enc', 'outcome_note_enc', 'phone_enc'],
    // WP-15c, decision 39: the words of a review are deleted, the stars stay as a number (ReviewDataTest).
    'reviews' => ['comment', 'comment_enc'],
    // WP-13b: why staff changed a wallet, and the account that money of it went to; its last four digits stay with the money (MoneyDataTest).
    // WP-25: what staff noted when they decided about a line of misuse; it stays with the line for its years, and the page asks for no name.
    'fraud_signals' => ['decided_note'],
    'wallet_adjustments' => ['reason'], 'wallet_payouts' => ['account_enc'],
    // WP-19: the words of a chat stay with the health record; why a doctor gave it back is emptied (ChatsTest).
    'doctor_chat_messages' => ['body_enc'], 'doctor_chats' => ['release_reason'],
    // WP-18: the name of a file is emptied by the section of the vault, whichever module stored it.
    'files' => ['original_name_enc'],
    // WP-19: why a doctor opened the record in an emergency and what the office said of it stay with the access log, for its years (EmergencyReviewTest).
    'emergency_accesses' => ['reason', 'review_note_enc'],
    // WP-24: what was reported, found and done stays with the incident for its years (IncidentsDataTest).
    'incidents' => ['actions_enc', 'description_enc', 'root_cause_enc'], 'incident_events' => ['note_enc'],
    // WP-22: where they live and who came to them (OrdersAtDeletionTest).
    'service_orders' => ['address_enc', 'visitor_name_enc', 'visitor_phone_enc'],
    // WP-20: what the AI wrote about them (WordsAreErasedTest).
    'ai_drafts' => ['content_enc'],
    // WP-16: what was written beside a call, and what the doctor said about how it ended: they stay sealed with the health record, and the
    // outcome says so (CallRightsTest).
    // WP-17: so does the reason a doctor gave for closing without a prescription.
    'call_messages' => ['body_enc'], 'consults' => ['close_reason_enc', 'service_outcome_note'],
    // WP-16: why somebody asked to see a recording again, what the office answered, and the remarks of a review are emptied. Why staff opened
    // a recording stays as typed, in a log nobody can change: it is the proof of who saw it and why (CallRightsTest).
    'recording_requests' => ['reason_enc', 'decision_reason'], 'quality_reviews' => ['comments_enc'], 'recording_access_logs' => ['reason'],
];

/** Of the same shape, but a secret or a word of the program; all of them go with the login. */
const ERASE_SECRETS = [
    'auth_tickets' => ['state_enc'], 'device_sessions' => ['push_token_enc', 'voip_token_enc'], 'personal_access_tokens' => ['name'],
    'user_two_factor' => ['disabled_reason', 'pending_secret_enc', 'recovery_codes_enc', 'secret_enc'],
    // WP-18: a word of the program; it goes with the upload.
    'upload_sessions' => ['refuse_reason'],
];
// WP-13: words of the program in the records of the money, which stay. The page of the bank is empty when an attempt ends (a CHECK), and an open one blocks the deletion.
const ERASE_NOBODY_WROTE = [
    'ledger_accounts' => ['name'], 'payments' => ['hold_reason', 'page_address_enc', 'unused_reason'], 'refunds' => ['reason_code'],
    // The new account of a doctor who has left: empty once the question is answered (a CHECK), and an open question about this login blocks its deletion.
    'money_approvals' => ['account_enc'],
    // WP-16: why somebody could not come in or was taken out, each a word of a list in the database.
    'call_participants' => ['removed_reason', 'tried_reason'],
    // WP-24: why a report was not made, a word of ours.
    'export_jobs' => ['failed_reason'],
    // WP-15c: why a review is not shown, a word of the list of the desk (ReviewReasons).
    'reviews' => ['reject_reason'],
    // WP-22: why money goes back, a step of the history and why a lab took a report back, each a word of a list.
    'service_orders' => ['refund_reason'], 'service_order_events' => ['note'], 'vault_items' => ['withdrawn_reason'],
];

it('goes red for a column of its own tables in which somebody can write and that has no rule here', function (): void {
    $tables = array_merge(...array_map(fn (PersonDataSection $section): array => $section->tables(), app(PersonDataRegistry::class)->sections()));
    $found = array_map(fn (object $row): string => "{$row->t}.{$row->c}", DB::select("SELECT table_name AS t, column_name AS c FROM information_schema.columns
        WHERE table_schema = current_schema() AND udt_name IN ('text', 'varchar', 'citext') AND table_name = ANY (?::text[])
          AND (column_name ~ '_enc$|note|reason|comment|message|description' OR column_name IN ('name', 'email', 'display_name', 'substance', 'substance_generic'))
        ORDER BY 1, 2", ['{'.implode(',', $tables).'}']));

    $ruled = [];
    foreach ([ERASE_TYPED, ERASE_SECRETS, ERASE_NOBODY_WROTE] as $list) {
        foreach ($list as $table => $columns) {
            array_push($ruled, ...array_map(fn (string $column): string => "{$table}.{$column}", $columns));
        }
    }
    expect(array_values(array_diff($found, $ruled)))->toBe([])
        ->and(array_values(array_diff($ruled, $found)))->toBe([]);
});

it('gives every table of the map that is WP-08\'s to exactly one section', function (): void {
    $claims = array_count_values(array_merge(...array_map(fn (PersonDataSection $section): array => $section->tables(), app(PersonDataRegistry::class)->sections())));
    $mine = array_unique(array_map(fn (string $column): string => explode('.', $column)[0],
        array_keys(array_filter((new PersonDataMap)->rows(), fn (array $row): bool => $row['owner_wp'] === 'WP-08'))));

    expect(array_values(array_filter($mine, fn (string $table): bool => ($claims[$table] ?? 0) !== 1)))->toBe([])
        // On the map of the test every row is built, so a claim that is missing or double shows here too.
        ->and(array_values(array_filter(app(PersonDataMap::class)->claimProblems(app(PersonDataRegistry::class)), fn (string $line): bool => preg_match('/ ('.implode('|', $mine).')\b/', $line) === 1)))->toBe([]);
});

// ---- a person without a login ----

it('erases a dependant: the record is a tombstone, the family and its managers stay as they are', function (): void {
    [$holder, , $group, $child] = RightsFixtures::family('Karim Ali', 'Tuni');
    $nurse = RightsFixtures::caregiver($child);
    $offer = AccountInvitation::factory()->create(['kind' => 'own_account', 'family_group_id' => $group->id, 'person_id' => $child->id, 'invite_code_hash' => null, 'invited_by' => $holder->id]);
    AccountNotices::sendAfterCommit($holder, 'accounts.dependant_restored', ['name' => 'Tuni'], personId: $child->id);

    $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $child, $holder));

    $row = eraseRow('persons', $child->id);
    expect($request->status)->toBe('done')
        ->and($row['display_name'])->toBe('Erased person')
        ->and($row['erased_at'])->not->toBeNull()
        ->and(FamilyMember::query()->where('person_id', $child->id)->sole()->left_at)->not->toBeNull()
        ->and($group->refresh()->holder_user_id)->toBe($holder->id)
        ->and($holder->refresh()->status)->toBe('active')
        ->and(AccountInvitation::query()->whereKey($offer->id)->exists())->toBeFalse()
        ->and(DB::table('access_grants')->where('grantee_id', $nurse->id)->whereNull('revoked_at')->count())->toBe(0)
        ->and(DB::table('notifications')->where('person_id', $child->id)->count())->toBe(0)
        ->and(DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_id', $holder->id)->where('code', 'FAD')->whereNull('revoked_at')->count())->toBe(0)
        ->and(ErasureFixtures::log($child)['persons tombstoned'])->toBe(1);
});

it('erases a dependant the family removed long ago', function (): void {
    [$holder, , $group, $child] = RightsFixtures::family();
    $staff = AccessFixtures::staff(['OPS']);
    RightsFixtures::remove($holder, $group, $child);
    $this->clock->advance('31 days');

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $child->refresh(), $staff, [$holder->id], ['origin' => 'operations']));

    expect($child->refresh()->erased_at)->not->toBeNull()
        ->and($child->display_name)->toBe('Erased person');
});

it('ends what an erased parent had asked for a child, and leaves the child', function (): void {
    ['user' => $user, 'person' => $person, 'child' => $child] = ErasureFixtures::everywhere();
    $asked = DataRightsRequest::factory()->create(['person_id' => $child->id, 'requested_by' => $user->id, 'type' => 'correction']);

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    expect($asked->refresh()->status)->toBe('cancelled')
        ->and($child->refresh()->erased_at)->toBeNull()
        ->and($child->display_name)->toBe('Tuni');
});

// ---- all or nothing, and only through the door ----

it('erases nothing at all when one section fails, sends no text and queues no file', function (): void {
    ['person' => $person, 'phone' => $phone] = ErasureFixtures::everywhere();
    app()->bind('erase.broken', fn (): PersonDataSection => new class implements PersonDataSection
    {
        public function key(): string
        {
            return 'zz.broken';
        }

        public function tables(): array
        {
            return [];
        }

        public function export(string $personId, ExportBundle $bundle): void {}

        public function erase(string $personId, ErasureContext $ctx): ErasureReport
        {
            throw new RuntimeException('this part cannot erase');
        }
    });
    app()->tag(['erase.broken'], PersonDataRegistry::SECTIONS);
    $request = ErasureFixtures::due($this->clock, $person);
    ErasureFixtures::templates();
    Queue::fake([DeleteErasedFilesJob::class]);
    $photos = DB::table('phone_change_evidence')->whereNotNull('request_id')->count();

    expect(fn () => ErasureFixtures::run($request))->toThrow(RuntimeException::class, 'this part cannot erase')
        ->and($person->refresh()->display_name)->toBe('Rahima Begum')
        ->and($person->erased_at)->toBeNull()
        ->and($request->refresh()->status)->toBe('switched_off')
        ->and(DB::table('person_identities')->where('person_id', $person->id)->count())->toBe(1)
        ->and(DB::table('deletion_logs')->where('trigger', 'data_rights')->count())->toBe(0)
        ->and(User::query()->findOrFail($person->user_id)->status)->toBe('closed')
        ->and($photos)->toBe(1)
        ->and(DB::table('phone_change_evidence')->whereNotNull('request_id')->count())->toBe(1)
        // Nothing leaves the house for a run that was rolled back.
        ->and(AccessFixtures::texts($phone, 'accounts.account_deleted'))->toBe([])
        ->and(Queue::pushed(DeleteErasedFilesJob::class))->toHaveCount(0);
});

it('holds the families in id order, the person, the logins and the request before it writes anything', function (): void {
    ['person' => $person, 'group' => $group, 'user' => $user, 'heir' => $heir] = ErasureFixtures::everywhere();
    // A family they were once in counts too.
    [, $aunt] = PeopleFixtures::patient('Salma Khatun');
    $old = PeopleFixtures::group($aunt);
    PeopleFixtures::adult($old, $person)->forceFill(['left_at' => now()])->save();
    $request = ErasureFixtures::due($this->clock, $person);
    $seen = [];
    DB::listen(function (QueryExecuted $query) use (&$seen): void {
        $lock = preg_match('/^UPDATE (family_groups|persons|users) SET updated_at = updated_at/i', $query->sql, $table) === 1 ? $table[1] : null;
        $lock ??= preg_match('/^select .* from "data_rights_requests" .* for update$/i', $query->sql) === 1 ? 'request' : null;
        $lock ??= preg_match('/^\s*(insert|update|delete)/i', $query->sql) === 1 ? 'write' : null;
        if ($lock !== null) {
            $seen[] = [$lock, (string) ($query->bindings[0] ?? '')];
        }
    });

    ErasureFixtures::run($request);

    $locks = array_slice($seen, 0, (int) array_search('write', array_column($seen, 0), true));
    $of = fn (string $kind): array => array_values(array_unique(array_column(array_filter($locks, fn (array $lock): bool => $lock[0] === $kind), 1)));
    $groups = [$group->id, $old->id];
    sort($groups);
    $logins = $of('users');
    $sorted = $logins;
    sort($sorted);
    expect(array_values(array_unique(array_column($locks, 0))))->toBe(['family_groups', 'persons', 'users', 'request'])
        ->and($of('family_groups'))->toBe($groups)
        ->and($of('persons'))->toBe([$person->id])
        ->and($logins)->toBe($sorted)
        ->and(array_diff([$user->id, $heir->id], $logins))->toBe([]);
});

it('writes the erased login and the ended request together or not at all', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = ErasureFixtures::due($this->clock, $person);
    $login = null;
    // The last write of the run fails, after the login was emptied.
    DataRightsRequest::updating(function (DataRightsRequest $row) use ($user, &$login): void {
        if ($row->status === 'done') {
            $login = DB::table('users')->where('id', $user->id)->value('status');
            throw new RuntimeException('the last write failed');
        }
    });

    expect(fn () => ErasureFixtures::run($request))->toThrow(RuntimeException::class, 'the last write failed')
        ->and($login)->toBe('erased')
        ->and(DB::table('users')->where('id', $user->id)->value('status'))->toBe('closed')
        ->and(DB::table('users')->where('id', $user->id)->value('phone_enc'))->not->toBeNull()
        ->and($request->refresh()->status)->toBe('switched_off')
        ->and($person->refresh()->erased_at)->toBeNull();
});

it('refuses in the two Actions what is not theirs to erase', function (): void {
    [$holder, , , $child] = RightsFixtures::family();
    [, $own] = PeopleFixtures::patient();
    [, $open] = PeopleFixtures::patient();
    $asked = DeletionFixtures::asked($open, User::query()->findOrFail($open->user_id));
    $childOff = DeletionFixtures::off($child, $holder);
    $ownOff = DeletionFixtures::off($own);
    $try = fn (string $action, DataRightsRequest $request) => fn () => DB::transaction(fn () => app($action)->handle($request));

    expect($try(EraseAccount::class, $childOff))->toThrow(LogicException::class)
        ->and($try(EraseDependant::class, $ownOff))->toThrow(LogicException::class)
        ->and($try(EraseAccount::class, $asked))->toThrow(LogicException::class);
    $ownOff->forceFill(['stopped_at' => now(), 'stopped_by' => 'export_open'])->save();
    expect($try(EraseAccount::class, $ownOff))->toThrow(LogicException::class, 'stopped');
    $ownOff->forceFill(['stopped_at' => null, 'stopped_by' => null])->save();
    LegalHold::factory()->create(['person_id' => $own->id]);
    expect($try(EraseAccount::class, $ownOff))->toThrow(LogicException::class, 'legal hold')
        ->and(Person::query()->whereNotNull('erased_at')->count())->toBe(0);
});

// ---- after the commit ----

it('sends one last text to the number they had', function (): void {
    ErasureFixtures::templates();
    [$user, $person] = PeopleFixtures::patient();
    DB::table('users')->where('id', $user->id)->update(['locale' => 'en']);
    $phone = (string) $user->phone_enc;

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    expect(AccessFixtures::texts($phone, 'accounts.account_deleted'))->toHaveCount(1)
        ->and(AccessFixtures::texts($phone, 'accounts.account_deleted')[0])->toContain('account is deleted.')
        ->and(AccessFixtures::texts($phone, 'security.two_step_forced_on'))->toBe([]);
});

it('stays erased when that text cannot be sent, and reports it', function (): void {
    Exceptions::fake();
    DB::table('notification_templates')->where('key', 'accounts.account_deleted')->update(['status' => 'retired']);
    [, $person] = PeopleFixtures::patient();

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    expect($person->refresh()->erased_at)->not->toBeNull();
    Exceptions::assertReported(LogicException::class);
});

it('deletes the export file itself, with one log row of the same run', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [, $export] = RightsFixtures::export($user, $person);
    expect(RightsFixtures::rawObject((string) $export->file_id))->not->toBeNull();

    $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    $row = DB::table('deletion_logs')->where('data_type', 'files')->sole();
    expect(RightsFixtures::rawObject((string) $export->file_id))->toBeNull()
        ->and(StoredFile::query()->findOrFail($export->file_id)->isDeleted())->toBeTrue()
        ->and([$row->record_id, $row->person_id, $row->files_deleted, $row->rule_key, $row->rule_value])->toBe([$export->file_id, $person->id, 1, 'data_rights.deletion_request', $request->id])
        ->and($row->job_run_id)->toBe(DB::table('deletion_logs')->where('data_type', 'persons')->value('job_run_id'));
});

// ---- the ID photo: never left without a row that finds it again (review W8F2, H2) ----

/** An erased person whose number move had a photo, with the object really stored. @return array{0: StoredFile, 1: string, 2: Person} the photo, their number, the person */
function erasePhoto(): array
{
    ErasureFixtures::templates();
    [$user, $person] = PeopleFixtures::patient();
    MoveFixtures::request($user)->forceFill(['status' => 'rejected', 'new_phone_enc' => null])->save();
    $file = StoredFile::query()->findOrFail(DB::table('phone_change_evidence')->value('file_id'));
    expect(RightsFixtures::rawObject($file->id))->not->toBeNull();

    return [$file, (string) $user->phone_enc, $person];
}

it('deletes the ID photo and its row together, with a log row of the run for each', function (): void {
    [$file, , $person] = erasePhoto();

    $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    $run = DB::table('deletion_logs')->where('data_type', 'persons')->value('job_run_id');
    $rows = DB::table('deletion_logs')->whereIn('data_type', ['files', 'phone_change_evidence'])->where('method', 'deleted')->orderBy('data_type')->get();
    expect(RightsFixtures::rawObject($file->id))->toBeNull()
        ->and($file->refresh()->isDeleted())->toBeTrue()
        ->and(DB::table('phone_change_evidence')->count())->toBe(0)
        ->and($rows->map(fn (object $row): array => [$row->data_type, $row->files_deleted, $row->person_id, $row->rule_value, $row->job_run_id])->all())
        ->toBe([['files', 1, $person->id, $request->id, $run], ['phone_change_evidence', 0, $person->id, $request->id, $run]]);
});

it('sweeps up the ID photo with the daily purge when the job of the files was never queued, and still sends the last text', function (): void {
    Exceptions::fake();
    [$file, $phone, $person] = erasePhoto();
    $request = ErasureFixtures::due($this->clock, $person);
    ErasureFixtures::queueWithoutFiles();

    ErasureFixtures::run($request);

    expect($request->refresh()->status)->toBe('done')
        ->and($person->refresh()->erased_at)->not->toBeNull()
        ->and(RightsFixtures::rawObject($file->id))->not->toBeNull()
        ->and(AccessFixtures::texts($phone, 'accounts.account_deleted'))->toHaveCount(1);
    Exceptions::assertReported(fn (RuntimeException $failed): bool => $failed->getMessage() === 'the queue is away');

    $this->clock->advance(app(SettingsService::class)->int('accounts.phone_move_evidence_days').' days');
    app()->call([new PurgePhoneMoveEvidenceJob, 'handle']);

    expect(RightsFixtures::rawObject($file->id))->toBeNull()
        ->and($file->refresh()->isDeleted())->toBeTrue()
        ->and(DB::table('phone_change_evidence')->count())->toBe(0);
});

it('keeps the row of an ID photo the storage refused, tells operations and the admins, and the daily purge deletes both', function (): void {
    Exceptions::fake();
    [$file, , $person] = erasePhoto();
    $ops = AccessFixtures::staff(['OPS'], 'Ops One');
    $admin = AccessFixtures::staff(['ADM'], 'Admin One');
    Queue::fake([DeleteErasedFilesJob::class]);
    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));
    $job = Queue::pushed(DeleteErasedFilesJob::class)->sole();
    $storage = ErasureFixtures::storageRefuses($file->id);
    for ($try = 1; $try <= $job->tries; $try++) {
        expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class, 'the storage is down');
    }
    $job->failed(new RuntimeException('the storage is down'));

    expect(DB::table('phone_change_evidence')->pluck('file_id')->all())->toBe([$file->id])
        ->and($file->refresh()->isDeleted())->toBeFalse()
        ->and(DB::table('deletion_logs')->whereIn('data_type', ['files', 'phone_change_evidence'])->where('method', 'deleted')->count())->toBe(0)
        ->and(AccessFixtures::notices($ops, 'accounts.erased_files_left'))->toBe(1)
        ->and(AccessFixtures::notices($admin, 'accounts.erased_files_left'))->toBe(1);

    $storage->down = false;
    $this->clock->advance(app(SettingsService::class)->int('accounts.phone_move_evidence_days').' days');
    app()->call([new PurgePhoneMoveEvidenceJob, 'handle']);

    expect(RightsFixtures::rawObject($file->id))->toBeNull()
        ->and(DB::table('phone_change_evidence')->count())->toBe(0);
});

it('skips a file that is already deleted, so a second try of the job adds no row', function (): void {
    [, $person] = PeopleFixtures::patient();
    $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));
    $file = ErasureFixtures::file($person);
    $job = fn () => app()->call([new DeleteErasedFilesJob([$file], $request->id, (string) Str::uuid7()), 'handle']);

    $job();
    $job();

    expect(DB::table('deletion_logs')->where('data_type', 'files')->count())->toBe(1);
});

it('deletes no file for a request that has not ended', function (): void {
    [, $person] = PeopleFixtures::patient();
    $request = ErasureFixtures::due($this->clock, $person);
    $file = ErasureFixtures::file($person);

    expect(fn () => app()->call([new DeleteErasedFilesJob([$file], $request->id, (string) Str::uuid7()), 'handle']))->toThrow(ModelNotFoundException::class)
        ->and(StoredFile::query()->findOrFail($file)->isDeleted())->toBeFalse();
});
