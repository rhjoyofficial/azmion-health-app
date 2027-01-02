<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Database\Partitions;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Actions\DataRights\RunDeletion;
use App\Modules\Accounts\Jobs\DeleteErasedFilesJob;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\Accounts\Models\PersonCondition;
use App\Modules\Accounts\Models\PersonIdentity;
use App\Modules\Accounts\Models\PhoneChangeEvidence;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Accounts\Support\AccountNotices;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\Actions\RequestCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\TicketKind;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\QueueFake;
use RuntimeException;

/** Fixtures of the end of a deletion (WP-08 group F, part F2). */
final class ErasureFixtures
{
    /**
     * A deletion that is due: accepted 61 days ago, the last notice 7 days before the end, and the last day is over. The
     * test clock moves with it.
     *
     * @param  list<string>|null  $to  who got the last notice; null: the person's own login, or $askedBy
     * @param  array<string, mixed>  $row
     */
    public static function due(TestClock $clock, Person $person, ?User $askedBy = null, ?array $to = null, array $row = []): DataRightsRequest
    {
        $request = DeletionFixtures::off($person, $askedBy, $row);
        $clock->advance('53 days');
        $request->forceFill(['last_notice_at' => $clock->now(), 'last_notice_to' => $to ?? [(string) ($person->user_id ?? $askedBy?->id)]])->save();
        $clock->advance('8 days');
        // The monthly schedule makes them (core:partitions); a test that moves its clock does it here.
        SmallAccount::aside(fn () => app(Partitions::class)->ensureAll());

        return $request->refresh();
    }

    /** The real door: everything under its locks, and the checks the database makes at commit. */
    public static function run(DataRightsRequest $request): DataRightsRequest
    {
        app()->forgetScopedInstances();
        app(RunDeletion::class)->handle($request->id);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');

        return $request->refresh();
    }

    /** @return array<string, list<string>> table => the lines of the outcome about it */
    public static function outcome(DataRightsRequest $request): array
    {
        $tables = [];
        foreach (explode("\n", (string) $request->refresh()->outcome_enc) as $line) {
            [$table, $what] = explode(': ', $line, 2);
            $tables[$table][] = $what;
        }

        return $tables;
    }

    /** @return array<string, int> "table method" => rows of the deletion log about this person, by name */
    public static function log(Person $person): array
    {
        return DB::table('deletion_logs')->where('person_id', $person->id)->orderBy('data_type')->orderBy('method')
            ->selectRaw("data_type || ' ' || method AS what, count(*) AS n")->groupBy('data_type', 'method')->pluck('n', 'what')->map(fn ($n): int => (int) $n)->all();
    }

    /** A login of a doctor, who wrote something in care. */
    public static function doctor(): User
    {
        return User::factory()->kind('doctor')->create();
    }

    /**
     * Something in every table of M01, M02 and Core that can hold a thing of a person: Rahima Begum holds a family with
     * Karim Ali (who manages too) and a child, is cared for by Nasrin and cares for Abdul.
     *
     * @return array{user: User, person: Person, heir: User, heirPerson: Person, group: FamilyGroup, child: Person, nurse: User, abdul: User, abdulPerson: Person, phone: string, care: string}
     */
    public static function everywhere(): array
    {
        [$user, $person] = PeopleFixtures::patient('Rahima Begum');
        [$heir, $heirPerson] = PeopleFixtures::patient('Karim Ali');
        [$abdul, $abdulPerson] = PeopleFixtures::patient('Abdul Mia');
        DB::table('users')->whereIn('id', [$user->id, $heir->id, $abdul->id])->update(['locale' => 'en']);
        $group = PeopleFixtures::group($person);
        $group->forceFill(['name' => "Rahima's family"])->save();
        PeopleFixtures::adult($group, $heirPerson);
        $child = PeopleFixtures::dependant($group, 'Tuni');
        $nurse = RightsFixtures::caregiver($person, 'Nasrin Akter');
        $care = CaregiverLink::factory()->active()->create(['person_id' => $abdulPerson->id, 'caregiver_user_id' => $user->id, 'invited_by' => $abdul->id]);
        PeopleFixtures::sync($person);
        PeopleFixtures::share($person, $heir, ['bookings']);
        PeopleFixtures::share($heirPerson, $user, ['prescriptions']);

        PersonIdentity::factory()->create(['person_id' => $person->id]);
        PersonAllergy::factory()->create(['person_id' => $person->id, 'recorded_by' => $user->id]);
        PersonAllergy::factory()->create(['person_id' => $person->id, 'recorded_by' => self::doctor()->id, 'source' => 'doctor', 'substance' => 'Aspirin']);
        PersonCondition::factory()->create(['person_id' => $person->id, 'recorded_by' => $user->id]);
        PersonCondition::factory()->create(['person_id' => $person->id, 'recorded_by' => self::doctor()->id, 'text_enc' => 'Asthma']);
        PrivacyRule::factory()->create(['person_id' => $person->id, 'hidden_from_user_id' => $heir->id]);
        PrivacyRule::factory()->create(['person_id' => $heirPerson->id, 'hidden_from_user_id' => $user->id]);

        $phone = (string) $user->phone_enc;
        $hash = BlindIndex::of(BlindIndex::PHONE, $phone);
        AccountInvitation::factory()->create(['family_group_id' => $group->id, 'invited_by' => $user->id]);
        AccountInvitation::factory()->caregiver()->create(['person_id' => $person->id, 'invited_by' => $user->id]);
        AccountInvitation::factory()->create(['phone_hash' => $hash, 'phone_last3' => substr($phone, -3)]);
        AccountInvitation::factory()->create(['status' => 'accepted', 'accepted_user_id' => $user->id, 'responded_at' => now()]);

        DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $user->id, 'status' => 'received', 'type' => 'correction', 'details_enc' => 'My name is Rahima']);
        self::exportJob($person, $user, 'expired');
        $hold = LegalHold::factory()->create(['person_id' => $person->id]);
        $hold->forceFill(['released_by' => $hold->placed_by, 'released_at' => now(), 'release_reason' => 'The court order was lifted'])->save();

        self::signedInEverywhere($user, $person);

        AccountNotices::sendAfterCommit($user, 'accounts.holder_transferred', ['family' => $group->name]);
        AccountNotices::sendAfterCommit($heir, 'accounts.family_member_left', ['name' => 'Rahima Begum'], personId: $person->id);

        return ['user' => $user->refresh(), 'person' => $person->refresh(), 'heir' => $heir->refresh(), 'heirPerson' => $heirPerson, 'group' => $group->refresh(), 'child' => $child,
            'nurse' => $nurse, 'abdul' => $abdul->refresh(), 'abdulPerson' => $abdulPerson, 'phone' => $phone, 'care' => $care->id];
    }

    /** What the sign-in keeps about a login: devices, sessions, tokens, tickets, codes, events, moves of its number, texts and logs. */
    private static function signedInEverywhere(User $user, Person $person): void
    {
        $device = FactorsFixtures::device($user, current: false);
        $user->createToken('app', ['app:patient'])->accessToken->forceFill(['device_session_id' => $device->id])->save();
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $user->id, 'ip_address' => '10.0.0.1', 'user_agent' => 'test', 'payload' => 'x', 'last_activity' => time()]);
        app(IssueTicket::class)->handle(TicketKind::SecondStep, Surface::PatientWeb, (string) $user->phone_hash, $user->account_kind, $user->id, $device->id);
        app(RequestCode::class)->handle((string) $user->phone_enc, 'sign_in', Surface::PatientWeb, 'en');
        DB::table('auth_events')->insert(['user_id' => $user->id, 'event' => 'pin_ok', 'occurred_at' => now()]);
        DB::table('idempotency_keys')->insert(['user_id' => $user->id, 'key' => 'k1', 'route' => 'r', 'request_hash' => Bytea::literal(random_bytes(32)), 'response_body' => '{"name":"Rahima"}', 'expires_at' => now()->addDays(400)]);
        DB::table('access_logs')->insert(['occurred_at' => now(), 'user_id' => $user->id, 'role' => 'PAT', 'person_id' => $person->id, 'subject_type' => 'persons', 'subject_id' => $person->id, 'basis' => 'own']);
        DB::statement("INSERT INTO audit_logs (id, occurred_at, actor_user_id, action, subject_type, subject_id, row_hash) VALUES (uuidv7(), ?, ?, 'profile.updated', 'persons', ?, decode(repeat('ab', 32), 'hex'))", [now()->toIso8601String(), $user->id, $person->id]);

        $open = PhoneChangeRequest::factory()->create(['user_id' => $user->id, 'new_phone_enc' => '+8801711111111']);
        PhoneChangeEvidence::factory()->forRequest($open->id)->create();
        PhoneChangeRequest::factory()->create(['user_id' => $user->id, 'status' => 'completed', 'completed_at' => now()->addDays(60), 'new_phone_enc' => '+8801722222222',
            'check_note' => 'Spoke to Rahima Begum, the brother answered the old number']);
    }

    /** The published texts of F2, for a database whose seeder does not have them yet (out/W8F2-2, a patch for the lead). */
    public static function templates(): void
    {
        foreach ([['accounts.account_deleted', 'accounts.deletion_accepted', 'sms', 'Your {{brand}} account is deleted.'], ['accounts.erased_files_left', 'accounts.deletion_stopped', 'in_app', 'Files are left.']] as [$key, $like, $channel, $body]) {
            foreach (['bn', 'en'] as $locale) {
                if (! DB::table('notification_templates')->where('key', $key)->where('locale', $locale)->exists()) {
                    $row = (array) DB::table('notification_templates')->where('key', $like)->where('channel', $channel)->where('locale', $locale)->first();
                    DB::table('notification_templates')->insert(['id' => (string) Str::uuid7(), 'key' => $key, 'body' => $body] + $row);
                }
            }
        }
    }

    /**
     * The queue cannot take the job of the files: whoever dispatches it gets an error, every other job goes its way.
     *
     * @param  class-string  $job
     */
    public static function queueWithoutFiles(string $job = DeleteErasedFilesJob::class): void
    {
        $real = Queue::getFacadeRoot();
        Queue::swap(new class(app(), [$job], $real instanceof QueueManager ? $real : null) extends QueueFake
        {
            public function push($job, $data = '', $queue = null)
            {
                if (is_object($job) && $this->jobsToFake->contains($job::class)) {
                    throw new RuntimeException('the queue is away');
                }

                return parent::push($job, $data, $queue);
            }
        });
    }

    /** The storage refuses this one file, inside FileStore::delete(), until the switch is turned off. */
    public static function storageRefuses(string $fileId): object
    {
        $switch = new class
        {
            public bool $down = true;
        };
        DB::listen(function (QueryExecuted $query) use ($fileId, $switch): void {
            if ($switch->down && str_starts_with($query->sql, 'update "files"') && in_array($fileId, $query->bindings, true)) {
                throw new RuntimeException('the storage is down');
            }
        });

        return $switch;
    }

    /** @return string the id of the export */
    public static function exportJob(Person $person, User $by, string $status, ?string $fileId = null): string
    {
        $id = strtolower((string) Str::uuid7());
        DB::table('export_jobs')->insert(['id' => $id, 'kind' => 'my_data', 'requested_by' => $by->id, 'person_id' => $person->id, 'params' => '{}', 'status' => $status,
            'file_id' => $fileId, 'expires_at' => $status === 'ready' ? now()->addDay() : null]);

        return $id;
    }

    /** A stored file nobody has put an object for: the row is what these tests look at. */
    public static function file(?Person $owner = null, string $bucket = 'exports'): string
    {
        $id = strtolower((string) Str::uuid7());
        DB::table('files')->insert(['id' => $id, 'bucket' => $bucket, 'object_key' => "{$bucket}/{$id}", 'mime' => 'application/zip', 'size_bytes' => 10,
            'sha256' => Bytea::literal(random_bytes(32)), 'encryption' => 'bucket', 'owner_person_id' => $owner?->id]);

        return $id;
    }
}
