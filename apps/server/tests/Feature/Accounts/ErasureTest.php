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
use App\Models\User;
use App\Modules\Accounts\Actions\DataRights\EraseAccount;
use App\Modules\Accounts\Actions\DataRights\EraseDependant;
use App\Modules\Accounts\Jobs\DeleteErasedFilesJob;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountNotices;
use Database\Seeders\Admin\AreaSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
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

/** The published text of the last SMS, until the seeder has it (a patch for the lead). */
function eraseLastText(): void
{
    foreach (['bn' => '{{brand}}: আপনার অ্যাকাউন্ট মুছে গেছে।', 'en' => '{{brand}}: Your account was deleted.'] as $locale => $body) {
        if (! DB::table('notification_templates')->where('key', 'accounts.account_deleted')->where('locale', $locale)->exists()) {
            $like = DB::table('notification_templates')->where('key', 'accounts.deletion_accepted')->where('channel', 'sms')->where('locale', $locale)->first();
            DB::table('notification_templates')->insert(['id' => (string) Str::uuid7(), 'key' => 'accounts.account_deleted', 'body' => $body] + (array) $like);
        }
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

it('ends the other open requests with an outcome and empties what was written in every earlier one', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $open = DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $user->id, 'type' => 'correction', 'details_enc' => 'My name is Rahima']);
    $done = DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $user->id, 'type' => 'correction', 'status' => 'in_progress', 'details_enc' => 'Rahima, not Rohima']);
    $done->forceFill(['status' => 'done', 'outcome_enc' => 'Changed'])->save();

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    expect($open->refresh()->status)->toBe('cancelled')
        ->and($open->outcome_enc)->toBe('account deleted')
        ->and($open->details_enc)->toBeNull()
        ->and($done->refresh()->status)->toBe('done')
        ->and($done->details_enc)->toBeNull()
        ->and($done->outcome_enc)->toBe('Changed')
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
        ->and(DB::table('phone_change_evidence')->count())->toBe(0)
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

it('leaves the name of the erased person readable nowhere in M01, M02 and the notices', function (): void {
    ['person' => $person] = ErasureFixtures::everywhere();
    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    $found = [];
    foreach (DB::select("SELECT table_name AS t, column_name AS c FROM information_schema.columns JOIN information_schema.tables USING (table_schema, table_name)
        WHERE table_schema = current_schema() AND table_type = 'BASE TABLE' AND data_type IN ('text', 'character varying', 'jsonb') AND column_name NOT LIKE '%\\_enc'") as $column) {
        if (DB::table($column->t)->whereRaw("\"{$column->c}\"::text LIKE '%Rahima%'")->exists()) {
            $found[] = "{$column->t}.{$column->c}";
        }
    }
    $sealed = Notification::query()->get()->filter(fn (Notification $row): bool => str_contains($row->title.$row->body_enc, 'Rahima'))->count();

    expect($found)->toBe([])->and($sealed)->toBe(0);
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
        ->and($rows->pluck('data_type')->intersect(['consent_records', 'access_grants', 'caregiver_links', 'family_members', 'auth_events', 'access_logs', 'message_logs'])->all())->toBe([]);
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
    'ai_chat_messages' => 'ai_chat_sessions', 'ai_draft_items' => 'ai_drafts', 'ai_live_prompts' => 'consults', 'complaint_events' => 'complaints', 'consult_notes' => 'consults',
    'critical_alerts' => 'consults', 'incident_events' => 'incidents', 'intake_forms' => 'bookings', 'payment_events' => 'checkouts', 'prescription_tests' => 'prescriptions',
    'prescription_versions' => 'prescriptions', 'quality_reviews' => 'consults', 'referrals' => 'consults', 'service_order_events' => 'service_orders', 'transcript_segments' => 'consults',
    'bionic_customers' => 'bionic_links',
    // No patient: a text, a product, a company, a role of staff, or a queue of the framework.
    'consent_documents' => null, 'corporate_accounts' => null, 'doctor_templates' => null, 'failed_jobs' => null, 'hospitals' => null, 'job_batches' => null, 'jobs' => null,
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
        expect($line)->toMatch('/plan-WP-08 decisions? \d+/');
    }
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

it('erases nothing at all when one section fails', function (): void {
    ['person' => $person] = ErasureFixtures::everywhere();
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

    expect(fn () => ErasureFixtures::run($request))->toThrow(RuntimeException::class, 'this part cannot erase')
        ->and($person->refresh()->display_name)->toBe('Rahima Begum')
        ->and($person->erased_at)->toBeNull()
        ->and($request->refresh()->status)->toBe('switched_off')
        ->and(DB::table('person_identities')->where('person_id', $person->id)->count())->toBe(1)
        ->and(DB::table('deletion_logs')->where('trigger', 'data_rights')->count())->toBe(0)
        ->and(User::query()->findOrFail($person->user_id)->status)->toBe('closed');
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
    eraseLastText();
    [$user, $person] = PeopleFixtures::patient();
    DB::table('users')->where('id', $user->id)->update(['locale' => 'en']);
    $phone = (string) $user->phone_enc;

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    expect(AccessFixtures::texts($phone, 'accounts.account_deleted'))->toHaveCount(1)
        ->and(AccessFixtures::texts($phone, 'accounts.account_deleted')[0])->toContain('Your account was deleted.')
        ->and(AccessFixtures::texts($phone, 'security.two_step_forced_on'))->toBe([]);
});

it('stays erased when that text cannot be sent, and reports it', function (): void {
    Exceptions::fake();
    DB::table('notification_templates')->where('key', 'accounts.account_deleted')->delete();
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
