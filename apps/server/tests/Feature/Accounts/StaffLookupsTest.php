<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Core\Notify\Models\Notification;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\StaffLookup;
use App\Modules\Accounts\Support\StaffLookupPage;
use App\Modules\Accounts\Support\StaffLookups;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 36, "A search is a POST, never a GET": Support\StaffLookups is the one place behind the look-up
 * pages of the admin panel (AD-09 patient look-up, AD-57 consent log, the account history). It writes the audit row
 * (with the reason) and the access row, adds to ONE daily count per staff user and Dhaka day, tells every active admin
 * once when that count passes `accounts.patient_lookup_daily_alert`, and keeps in the staff user's own session a random
 * id with the page it belongs to, the found user and person id (or none), the reason and the end time
 * (`sessions.step_up_minutes`). An id that is unknown, past its time, of the other page, of another session or of
 * another login gives the same answer: nothing.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** A staff login that is the actor of the request, and a request that carries a session of its own. @return array{0: User, 1: Request} */
function staffLookupsActor(string $role = 'OPS'): array
{
    $staff = AccessFixtures::staff([$role], 'Sadia Support');
    test()->actingAs($staff);
    app(AuditContext::class)->setActorRole($role);

    return [$staff, staffLookupsRequest($staff)];
}

/** A request of $staff with a new session (another browser, or the same login after a new sign-in). */
function staffLookupsRequest(?User $staff): Request
{
    $request = Request::create('/admin/accounts/search', 'POST');
    $request->setLaravelSession(new Store('dorodi_session', new ArraySessionHandler(120)));
    $request->setUserResolver(fn (): ?User => $staff);

    return $request;
}

/** @return list<object> the audit rows of these actions, oldest first */
function staffLookupsAudit(string ...$actions): array
{
    return DB::table('audit_logs')->whereIn('action', $actions)->orderBy('occurred_at')->orderBy('id')->get()->all();
}

function staffLookupsAlert(int $count): void
{
    app(SettingsService::class)->asSystem()->set('accounts.patient_lookup_daily_alert', $count, SettingScope::global(), 'Test');
}

it('keeps a look-up that found a patient in the session under a random id, and writes the audit and access rows', function (): void {
    [$staff, $request] = staffLookupsActor();
    [$patient, $person] = PeopleFixtures::patient();

    $id = app(StaffLookups::class)->open($request, StaffLookupPage::Accounts, $patient, $person, 'The patient called about a locked account');

    // The id is random and names nothing: no phone, no user id, no person id.
    $phone = (string) $patient->phone_enc;
    expect($id)->toMatch('/\A[A-Za-z0-9]{40}\z/')
        ->and($id)->not->toContain(substr($phone, -6))
        ->and($id)->not->toContain($patient->id)
        ->and($id)->not->toContain($person->id);

    // What the session keeps: exactly these values, nothing about the number.
    $kept = $request->session()->get(StaffLookups::SESSION);
    expect($kept)->toBeArray()->toHaveCount(1)
        ->and(array_keys($kept))->toBe([$id])
        ->and($kept[$id])->toBe([
            'page' => 'accounts',
            'staff' => $staff->id,
            'user_id' => $patient->id,
            'person_id' => $person->id,
            'reason' => 'The patient called about a locked account',
            'ends_at' => $this->clock->now()->addMinutes(10)->getTimestamp(),
            'others' => [],
            'left_by' => null,
        ])
        ->and(json_encode($request->session()->all()))->not->toContain(substr($phone, -6));

    // The audit row: who, on whom, why. No phone in it.
    $audit = staffLookupsAudit(StaffLookups::SEARCHED_ACCOUNT);
    expect($audit)->toHaveCount(1)
        ->and($audit[0]->actor_user_id)->toBe($staff->id)
        ->and($audit[0]->actor_role)->toBe('OPS')
        ->and($audit[0]->subject_type)->toBe('users')
        ->and($audit[0]->subject_id)->toBe($patient->id)
        ->and($audit[0]->reason)->toBe('The patient called about a locked account')
        ->and(json_decode((string) $audit[0]->after, true))->toBe(['has_match' => true])
        ->and(json_encode([$audit[0]->before, $audit[0]->after, $audit[0]->reason]))->not->toContain(substr($phone, -6));

    // The access row: a staff read of that person's account.
    $access = DB::table('access_logs')->get()->all();
    expect($access)->toHaveCount(1)
        ->and($access[0]->user_id)->toBe($staff->id)
        ->and($access[0]->role)->toBe('OPS')
        ->and($access[0]->person_id)->toBe($person->id)
        ->and($access[0]->subject_type)->toBe('users')
        ->and($access[0]->subject_id)->toBe($patient->id)
        ->and($access[0]->basis)->toBe('staff_permission');
});

it('answers a look-up that found nobody alike: an id, the audit row and the count, and no access row', function (): void {
    [$staff, $request] = staffLookupsActor();

    $id = app(StaffLookups::class)->open($request, StaffLookupPage::Accounts, null, null, 'A caller gave this number on the phone');

    $kept = $request->session()->get(StaffLookups::SESSION);
    expect($id)->toMatch('/\A[A-Za-z0-9]{40}\z/')
        ->and($kept[$id])->toBe([
            'page' => 'accounts',
            'staff' => $staff->id,
            'user_id' => null,
            'person_id' => null,
            'reason' => 'A caller gave this number on the phone',
            'ends_at' => $this->clock->now()->addMinutes(10)->getTimestamp(),
            'others' => [],
            'left_by' => null,
        ]);

    // The row stands on the staff user who searched (there is nobody else to name) and says only "no match".
    $audit = staffLookupsAudit(StaffLookups::SEARCHED_ACCOUNT);
    expect($audit)->toHaveCount(1)
        ->and($audit[0]->subject_type)->toBe('users')
        ->and($audit[0]->subject_id)->toBe($staff->id)
        ->and($audit[0]->reason)->toBe('A caller gave this number on the phone')
        ->and(json_decode((string) $audit[0]->after, true))->toBe(['has_match' => false])
        ->and(DB::table('access_logs')->count())->toBe(0)
        ->and(app(StaffLookups::class)->countToday($staff->id))->toBe(1);

    $found = app(StaffLookups::class)->find($request, StaffLookupPage::Accounts, $id);
    expect($found)->toBeInstanceOf(StaffLookup::class)
        ->and($found->userId)->toBeNull()
        ->and($found->personId)->toBeNull()
        ->and($found->found())->toBeFalse();
});

it('finds a live look-up of its page in its session, and writes nothing when it reads', function (): void {
    [$staff, $request] = staffLookupsActor();
    [$patient, $person] = PeopleFixtures::patient();
    $id = app(StaffLookups::class)->open($request, StaffLookupPage::Accounts, $patient, $person, 'The patient called about a locked account');
    $rows = [DB::table('audit_logs')->count(), DB::table('access_logs')->count()];

    $found = app(StaffLookups::class)->find($request, StaffLookupPage::Accounts, $id);

    expect($found)->toBeInstanceOf(StaffLookup::class)
        ->and($found->id)->toBe($id)
        ->and($found->page)->toBe(StaffLookupPage::Accounts)
        ->and($found->userId)->toBe($patient->id)
        ->and($found->personId)->toBe($person->id)
        ->and($found->reason)->toBe('The patient called about a locked account')
        ->and($found->endsAt->equalTo($this->clock->now()->addMinutes(10)))->toBeTrue()
        ->and($found->found())->toBeTrue()
        ->and([DB::table('audit_logs')->count(), DB::table('access_logs')->count()])->toBe($rows)
        ->and(app(StaffLookups::class)->countToday($staff->id))->toBe(1);
});

it('gives one answer, nothing, for an id that is unknown, past its time, of the other page, of another session or of another login', function (): void {
    [$staff, $request] = staffLookupsActor();
    [$patient, $person] = PeopleFixtures::patient();
    $lookups = app(StaffLookups::class);
    $id = $lookups->open($request, StaffLookupPage::Accounts, $patient, $person, 'The patient called about a locked account');
    $search = $lookups->open($request, StaffLookupPage::ConsentLog, $patient, $person, 'The patient asked what they agreed to');

    // Unknown, empty and malformed ids.
    foreach ([str_repeat('a', 40), '', '0', $id.'x', strtoupper($id) === $id ? strtolower($id) : strtoupper($id), '../'.$id] as $wrong) {
        expect($lookups->find($request, StaffLookupPage::Accounts, $wrong))->toBeNull();
    }

    // The other page: an AD-09 id never opens AD-57, and the other way round.
    expect($lookups->find($request, StaffLookupPage::ConsentLog, $id))->toBeNull()
        ->and($lookups->find($request, StaffLookupPage::Accounts, $search))->toBeNull()
        ->and($lookups->find($request, StaffLookupPage::ConsentLog, $search))->toBeInstanceOf(StaffLookup::class);

    // Another session of the same staff user (another browser).
    expect($lookups->find(staffLookupsRequest($staff), StaffLookupPage::Accounts, $id))->toBeNull();

    // Another login on the same session data (a session that changed hands keeps no look-up of the one before).
    $other = AccessFixtures::staff(['OPS'], 'Other Support');
    $request->setUserResolver(fn (): User => $other);
    expect($lookups->find($request, StaffLookupPage::Accounts, $id))->toBeNull();
    $request->setUserResolver(fn (): User => $staff);

    // Still live one second before its end; gone at its end and after it.
    $this->clock->advance('9 minutes 59 seconds');
    expect($lookups->find($request, StaffLookupPage::Accounts, $id))->toBeInstanceOf(StaffLookup::class);
    $this->clock->advance('1 second');
    expect($lookups->find($request, StaffLookupPage::Accounts, $id))->toBeNull();
    $this->clock->advance('1 hour');
    expect($lookups->find($request, StaffLookupPage::Accounts, $id))->toBeNull();
});

it('ends with the session: a look-up is gone once the session is flushed or made new', function (): void {
    [, $request] = staffLookupsActor();
    [$patient, $person] = PeopleFixtures::patient();
    $lookups = app(StaffLookups::class);
    $id = $lookups->open($request, StaffLookupPage::Accounts, $patient, $person, 'The patient called about a locked account');

    $request->session()->invalidate();

    expect($lookups->find($request, StaffLookupPage::Accounts, $id))->toBeNull()
        ->and(config('session.encrypt'))->toBeTrue();
});

it('lives sessions.step_up_minutes: the setting in force when the look-up is made', function (): void {
    [, $request] = staffLookupsActor();
    app(SettingsService::class)->asSystem()->set('sessions.step_up_minutes', 3, SettingScope::global(), 'Test');
    $lookups = app(StaffLookups::class);

    $id = $lookups->open($request, StaffLookupPage::Accounts, null, null, 'A caller gave this number on the phone');

    expect($lookups->find($request, StaffLookupPage::Accounts, $id)?->endsAt->equalTo($this->clock->now()->addMinutes(3)))->toBeTrue();
    $this->clock->advance('3 minutes');
    expect($lookups->find($request, StaffLookupPage::Accounts, $id))->toBeNull();
});

it('drops look-ups past their time when a new one is kept, so the session does not grow', function (): void {
    [, $request] = staffLookupsActor();
    $lookups = app(StaffLookups::class);
    $old = $lookups->open($request, StaffLookupPage::Accounts, null, null, 'A caller gave this number on the phone');
    $this->clock->advance('11 minutes');

    $new = $lookups->open($request, StaffLookupPage::Accounts, null, null, 'A second caller gave another number');

    expect(array_keys($request->session()->get(StaffLookups::SESSION)))->toBe([$new])
        ->and($new)->not->toBe($old);

    // And it never keeps more than the newest few, however fast they come.
    for ($i = 0; $i < StaffLookups::KEEP + 5; $i++) {
        $last = $lookups->open($request, StaffLookupPage::Accounts, null, null, 'A caller gave this number on the phone');
    }
    $kept = array_keys($request->session()->get(StaffLookups::SESSION));
    expect($kept)->toHaveCount(StaffLookups::KEEP)
        ->and(end($kept))->toBe($last);
});

it('refuses to keep a look-up without a signed-in staff user or without a session role', function (): void {
    [$patient, $person] = PeopleFixtures::patient();
    $request = staffLookupsRequest(null);

    expect(fn () => app(StaffLookups::class)->open($request, StaffLookupPage::Accounts, $patient, $person, 'The patient called about a locked account'))
        ->toThrow(LogicException::class)
        ->and(DB::table('audit_logs')->whereIn('action', StaffLookups::COUNTED)->count())->toBe(0)
        ->and(DB::table('access_logs')->count())->toBe(0);
});

it('writes the consent log search under its own action, on the person when the search named a dependant', function (): void {
    [$staff, $request] = staffLookupsActor('ADM');
    [, $parent] = PeopleFixtures::patient();
    $child = PeopleFixtures::dependant(PeopleFixtures::group($parent));

    // An admin may search the consent log without a reason (decision 28); the look-up is counted all the same.
    $id = app(StaffLookups::class)->open($request, StaffLookupPage::ConsentLog, null, $child, null);

    $audit = staffLookupsAudit(StaffLookups::SEARCHED_CONSENT_LOG);
    $access = DB::table('access_logs')->get()->all();
    expect($audit)->toHaveCount(1)
        ->and($audit[0]->subject_type)->toBe('persons')
        ->and($audit[0]->subject_id)->toBe($child->id)
        ->and($audit[0]->reason)->toBeNull()
        ->and($audit[0]->actor_role)->toBe('ADM')
        ->and($access)->toHaveCount(1)
        ->and($access[0]->person_id)->toBe($child->id)
        ->and($access[0]->subject_type)->toBe('persons')
        ->and($access[0]->subject_id)->toBe($child->id)
        ->and($access[0]->basis)->toBe('staff_permission')
        ->and($request->session()->get(StaffLookups::SESSION)[$id])->toMatchArray(['page' => 'consent_log', 'user_id' => null, 'person_id' => $child->id, 'reason' => null])
        ->and(app(StaffLookups::class)->countToday($staff->id))->toBe(1);
});

it('logs and counts the account history under a live look-up, with the reason of that look-up', function (): void {
    [$staff, $request] = staffLookupsActor();
    [$patient, $person] = PeopleFixtures::patient();
    $lookups = app(StaffLookups::class);
    $id = $lookups->open($request, StaffLookupPage::Accounts, $patient, $person, 'The patient called about a locked account');
    $this->clock->advance('1 minute');

    $account = $lookups->history($request, $lookups->find($request, StaffLookupPage::Accounts, $id));

    $audit = staffLookupsAudit(StaffLookups::READ_HISTORY);
    expect($account->id)->toBe($patient->id)
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->actor_user_id)->toBe($staff->id)
        ->and($audit[0]->subject_type)->toBe('users')
        ->and($audit[0]->subject_id)->toBe($patient->id)
        ->and($audit[0]->reason)->toBe('The patient called about a locked account')
        ->and(DB::table('access_logs')->where('person_id', $person->id)->where('basis', 'staff_permission')->count())->toBe(2)
        ->and($lookups->countToday($staff->id))->toBe(2)
        // Reading the history does not give the look-up more time.
        ->and($lookups->find($request, StaffLookupPage::Accounts, $id)?->endsAt->equalTo($this->clock->now()->addMinutes(9)))->toBeTrue();

    // A look-up that found nobody has no history to read.
    $miss = $lookups->open($request, StaffLookupPage::Accounts, null, null, 'A caller gave this number on the phone');
    expect(fn () => $lookups->history($request, $lookups->find($request, StaffLookupPage::Accounts, $miss)))->toThrow(LogicException::class)
        ->and($lookups->countToday($staff->id))->toBe(3);
});

it('opens the history of a patient account only: a look-up that names another kind of account, or a consent log search, is refused', function (): void {
    [$staff, $request] = staffLookupsActor();
    [$patient, $person] = PeopleFixtures::patient();
    $lookups = app(StaffLookups::class);

    // No search can find a staff account (the controllers read patient accounts only). Should one ever stand in a
    // session, the history still reads the account kind again and answers 404.
    $admin = AccessFixtures::staff(['ADM'], 'Admin One');
    $planted = new StaffLookup(str_repeat('p', 40), StaffLookupPage::Accounts, $admin->id, null, 'A planted look-up of a staff account', $this->clock->now()->addMinutes(5));
    expect(fn () => $lookups->history($request, $planted))->toThrow(ModelNotFoundException::class);

    // A consent log search gives no way into the account history.
    $search = $lookups->open($request, StaffLookupPage::ConsentLog, $patient, $person, 'The patient asked what they agreed to');
    expect(fn () => $lookups->history($request, $lookups->find($request, StaffLookupPage::ConsentLog, $search)))->toThrow(LogicException::class)
        ->and(staffLookupsAudit(StaffLookups::READ_HISTORY))->toBe([])
        ->and($lookups->countToday($staff->id))->toBe(1);
});

it('keeps one daily count for both pages and the history, per staff user and per Dhaka day', function (): void {
    // 2027-01-15 17:30 UTC is 23:30 in Dhaka: the day turns in half an hour.
    $this->clock->set('2027-01-15 17:30:00');
    [$staff, $request] = staffLookupsActor();
    [$patient, $person] = PeopleFixtures::patient();
    $lookups = app(StaffLookups::class);

    $id = $lookups->open($request, StaffLookupPage::Accounts, $patient, $person, 'The patient called about a locked account');
    $lookups->open($request, StaffLookupPage::ConsentLog, $patient, $person, 'The patient asked what they agreed to');
    $lookups->history($request, $lookups->find($request, StaffLookupPage::Accounts, $id));
    $lookups->open($request, StaffLookupPage::Accounts, null, null, 'A caller gave this number on the phone');
    expect($lookups->countToday($staff->id))->toBe(4);

    // Another staff user has a count of their own.
    [$other, $theirs] = staffLookupsActor('ADM');
    $lookups->open($theirs, StaffLookupPage::Accounts, $patient, $person, 'The patient called about a locked account');
    expect($lookups->countToday($other->id))->toBe(1)
        ->and($lookups->countToday($staff->id))->toBe(4);

    // After midnight in Dhaka the count starts again (18:00 UTC), although the UTC day is the same.
    $this->clock->set('2027-01-15 18:00:01');
    expect($lookups->countToday($staff->id))->toBe(0);
    test()->actingAs($staff);
    app(AuditContext::class)->setActorRole('OPS');
    $lookups->open($request, StaffLookupPage::Accounts, null, null, 'A caller gave this number on the phone');
    expect($lookups->countToday($staff->id))->toBe(1);
});

it('tells every active admin once when a staff user passes the daily count, with the name and the count and no patient data', function (): void {
    staffLookupsAlert(10);
    $admins = [AccessFixtures::staff(['ADM'], 'Admin One'), AccessFixtures::staff(['ADM'], 'Admin Two')];
    $locked = AccessFixtures::staff(['ADM'], 'Admin Locked');
    DB::table('users')->where('id', $locked->id)->update(['status' => 'locked']);
    [$staff, $request] = staffLookupsActor();
    [$patient, $person] = PeopleFixtures::patient('Rahima Begum');
    $lookups = app(StaffLookups::class);

    // Exactly at the count: nobody is told.
    for ($i = 0; $i < 10; $i++) {
        $lookups->open($request, StaffLookupPage::Accounts, $patient, $person, 'The patient called about a locked account');
    }
    expect(Notification::query()->where('template_key', 'accounts.patient_lookup_high')->count())->toBe(0);

    // The look-up that passes it: every active admin, once.
    $lookups->open($request, StaffLookupPage::ConsentLog, $patient, $person, 'The patient asked what they agreed to');
    $notices = Notification::query()->where('template_key', 'accounts.patient_lookup_high')->get();
    expect($notices->pluck('user_id')->sort()->values()->all())->toBe(collect($admins)->pluck('id')->sort()->values()->all());
    foreach ($notices as $notice) {
        $words = $notice->title.' '.$notice->body_enc;
        expect($words)->toContain('Sadia Support')->toContain('11')
            ->and($words)->not->toContain('Rahima')
            ->and($words)->not->toContain(substr((string) $patient->phone_enc, -4))
            ->and($words)->not->toContain('{{')
            ->and($notice->person_id)->toBeNull();
    }

    // Later look-ups of the same day tell nobody again, the history included.
    $id = $lookups->open($request, StaffLookupPage::Accounts, $patient, $person, 'The patient called about a locked account');
    $lookups->history($request, $lookups->find($request, StaffLookupPage::Accounts, $id));
    expect(Notification::query()->where('template_key', 'accounts.patient_lookup_high')->count())->toBe(2)
        ->and($lookups->countToday($staff->id))->toBe(13);
});

it('tells the admins again on a new day, and for each staff user by their own count', function (): void {
    staffLookupsAlert(10);
    $admin = AccessFixtures::staff(['ADM'], 'Admin One');
    [$staff, $request] = staffLookupsActor();
    $lookups = app(StaffLookups::class);
    $many = function (int $times) use ($lookups, $request): void {
        for ($i = 0; $i < $times; $i++) {
            $lookups->open($request, StaffLookupPage::Accounts, null, null, 'A caller gave this number on the phone');
        }
    };
    $told = fn (): int => Notification::query()->where('template_key', 'accounts.patient_lookup_high')->where('user_id', $admin->id)->count();

    $many(12);
    expect($told())->toBe(1);

    // The next Dhaka day: the count starts again and passing it tells again.
    $this->clock->advance('1 day');
    $many(10);
    expect($told())->toBe(1);
    $many(1);
    expect($told())->toBe(2);

    // A second staff user passes on their own count, not on the first one's.
    [$second, $theirs] = staffLookupsActor();
    for ($i = 0; $i < 10; $i++) {
        $lookups->open($theirs, StaffLookupPage::Accounts, null, null, 'A caller gave this number on the phone');
    }
    expect($told())->toBe(2);
    $lookups->open($theirs, StaffLookupPage::Accounts, null, null, 'A caller gave this number on the phone');
    expect($told())->toBe(3)
        ->and($lookups->countToday($second->id))->toBe(11);
});

it('still tells the admins when the alert count is lowered below a count already passed', function (): void {
    staffLookupsAlert(50);
    $admin = AccessFixtures::staff(['ADM'], 'Admin One');
    [, $request] = staffLookupsActor();
    $lookups = app(StaffLookups::class);
    for ($i = 0; $i < 20; $i++) {
        $lookups->open($request, StaffLookupPage::Accounts, null, null, 'A caller gave this number on the phone');
    }
    expect(Notification::query()->where('template_key', 'accounts.patient_lookup_high')->count())->toBe(0);

    // The count (20) is now far past the new line (10): the next look-up tells, although it is not the 11th.
    staffLookupsAlert(10);
    $lookups->open($request, StaffLookupPage::Accounts, null, null, 'A caller gave this number on the phone');
    $lookups->open($request, StaffLookupPage::Accounts, null, null, 'A caller gave this number on the phone');

    expect(Notification::query()->where('template_key', 'accounts.patient_lookup_high')->where('user_id', $admin->id)->count())->toBe(1);
});

it('has the words of the alert in both languages, seeded', function (): void {
    $rows = DB::table('notification_templates')->where('key', 'accounts.patient_lookup_high')->where('channel', 'in_app')
        ->where('status', 'published')->pluck('body', 'locale')->all();

    expect(array_keys($rows))->toEqualCanonicalizing(['bn', 'en'])
        ->and($rows['en'])->toContain('{{staff}}')->toContain('{{count}}')
        ->and($rows['bn'])->toContain('{{staff}}')->toContain('{{count}}');
});

it('says in the session nothing a later page could turn into a phone number', function (): void {
    [, $request] = staffLookupsActor();
    [$patient, $person] = PeopleFixtures::patient();
    $phone = (string) $patient->phone_enc;

    app(StaffLookups::class)->open($request, StaffLookupPage::Accounts, $patient, $person, 'The patient called about a locked account');

    $all = json_encode($request->session()->all());
    expect($all)->not->toContain($phone)
        ->and($all)->not->toContain(substr($phone, 3))
        ->and($all)->not->toContain(substr($phone, -6));
    expect(CarbonImmutable::createFromTimestamp(array_values($request->session()->get(StaffLookups::SESSION))[0]['ends_at'])->equalTo($this->clock->now()->addMinutes(10)))->toBeTrue();
});
