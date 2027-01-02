<?php

declare(strict_types=1);

use App\Core\Audit\AuditLogger;
use App\Core\Database\Partitions;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Sms\NoSmsGateway;
use App\Core\Notify\Sms\SmsAnswer;
use App\Core\Notify\Sms\SmsGateway;
use App\Core\Notify\Sms\SmsMessage;
use App\Models\User;
use App\Modules\Accounts\Actions\DataRights\EraseAccount;
use App\Modules\Accounts\Jobs\EraseDuePersonJob;
use App\Modules\Accounts\Jobs\LookAgainAtStoppedDeletionsJob;
use App\Modules\Accounts\Jobs\RunDueDeletionsJob;
use App\Modules\Accounts\Jobs\SendDeletionNoticeJob;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\DeletionChecks;
use App\Modules\Accounts\Support\DeletionDates;
use App\Modules\Accounts\Support\DeletionNotices;
use App\Modules\Accounts\Support\Erasure\FailedDeletion;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;
use Tests\Support\SmallAccount;

/*
 * plan-WP-08 decision 51 (CR-28): when a deletion ends and when it does not. The last notice, the notice that no longer
 * counts, the hourly run, the stop and the way out of it. Every doubt ends with the person still there.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->ops = AccessFixtures::staff(['OPS'], 'Ops One');
    DeletionFixtures::everythingIsBuilt();
});

/** Runs a job as the worker does. */
function dueJob(object $job): void
{
    app()->forgetScopedInstances();
    app()->call([$job, 'handle']);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
}

function dueErased(Person $person): bool
{
    return $person->refresh()->erased_at !== null;
}

/** The request as the run left it. @return array{status: string, stopped_by: string|null, notice: bool} */
function dueState(DataRightsRequest $request): array
{
    $request->refresh();

    return ['status' => $request->status, 'stopped_by' => $request->stopped_by, 'notice' => $request->last_notice_at !== null];
}

const DUE_WAITS = ['status' => 'switched_off', 'stopped_by' => null, 'notice' => true];

const DUE_NO_NOTICE = ['status' => 'switched_off', 'stopped_by' => null, 'notice' => false];

function dueEvent(User $user, string $event): void
{
    DB::table('auth_events')->insert(['user_id' => $user->id, 'event' => $event, 'occurred_at' => now()->format('Y-m-d H:i:s.uP')]);
}

/** The schedule of one hour: the look at stopped requests has its own line at 10:00, before the run (routes/console.php). */
function dueRun(int $hour): void
{
    if ($hour === 10) {
        dueJob(new LookAgainAtStoppedDeletionsJob);
    }
    dueJob(new RunDueDeletionsJob);
}

/** Sets the clock to an hour of the present day in Dhaka (UTC + 6). */
function dueHour(int $hour): void
{
    test()->clock->set(test()->clock->now()->addHours(6)->startOfDay()->addHours($hour)->subHours(6));
}

// ---- the end: nothing is erased too early or in doubt ----

it('erases when the last day is over, and not a second before', function (): void {
    [, $person] = PeopleFixtures::patient();
    $request = ErasureFixtures::due($this->clock, $person);
    $this->clock->set($request->erase_after);
    dueJob(new EraseDuePersonJob($request->id));
    expect(dueErased($person))->toBeFalse()->and(dueState($request))->toBe(DUE_WAITS);

    $this->clock->advance('1 second');
    dueJob(new EraseDuePersonJob($request->id));
    expect(dueErased($person))->toBeTrue()->and($request->refresh()->status)->toBe('done');
});

it('does nothing for a person who came back, and nothing a second time', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = ErasureFixtures::due($this->clock, $person);
    $request->forceFill(['status' => 'cancelled'])->save();
    $user->refresh()->forceFill(['status' => 'active', 'closed_at' => null])->save();
    dueJob(new EraseDuePersonJob($request->id));
    expect(dueErased($person))->toBeFalse()->and($request->refresh()->status)->toBe('cancelled');

    ErasureFixtures::templates();
    [$second, $other] = PeopleFixtures::patient();
    $phone = (string) $second->phone_enc;
    $done = ErasureFixtures::run(ErasureFixtures::due($this->clock, $other));
    $rows = DB::table('deletion_logs')->count();
    expect(AccessFixtures::texts($phone, 'accounts.account_deleted'))->toHaveCount(1);
    dueJob(new EraseDuePersonJob($done->id));
    expect(DB::table('deletion_logs')->count())->toBe($rows)
        ->and(AccessFixtures::texts($phone, 'accounts.account_deleted'))->toHaveCount(1);
});

it('erases nobody without a last notice, however long the date has passed', function (): void {
    [, $person] = PeopleFixtures::patient();
    $request = DeletionFixtures::off($person);
    $this->clock->advance('400 days');

    dueJob(new EraseDuePersonJob($request->id));

    expect(dueErased($person))->toBeFalse()->and(dueState($request))->toBe(DUE_NO_NOTICE);
});

it('leaves a stopped request alone until the look of the next day', function (): void {
    [, $person] = PeopleFixtures::patient();
    $request = ErasureFixtures::due($this->clock, $person);
    $request->forceFill(['stopped_at' => now(), 'stopped_by' => 'export_open'])->save();

    dueJob(new EraseDuePersonJob($request->id));

    expect(dueErased($person))->toBeFalse()->and(dueState($request)['stopped_by'])->toBe('export_open');
});

// ---- what stands in the way at the end ----

it('stops with the word of what stands in the way, writes nothing else, and tells staff once', function (string $word, Closure $arrange): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = ErasureFixtures::due($this->clock, $person);
    $arrange($user, $person);
    $before = [DB::table('persons')->where('id', $person->id)->value('display_name'), DB::table('deletion_logs')->count(), DB::table('users')->where('id', $user->id)->value('phone_enc')];

    dueJob(new EraseDuePersonJob($request->id));
    dueJob(new EraseDuePersonJob($request->id));

    $audit = AccessFixtures::audits('deletion.stopped');
    expect(dueState($request))->toBe(['status' => 'switched_off', 'stopped_by' => $word, 'notice' => true])
        ->and($request->stopped_at)->not->toBeNull()
        ->and([DB::table('persons')->where('id', $person->id)->value('display_name'), DB::table('deletion_logs')->count(), DB::table('users')->where('id', $user->id)->value('phone_enc')])->toBe($before)
        ->and(AccessFixtures::notices($this->ops, 'accounts.deletion_stopped'))->toBe(1)
        ->and($audit)->toHaveCount(1)
        ->and(json_decode((string) $audit[0]->after, true))->toBe(['stopped_by' => app(AuditLogger::class)->hmac($word)]);
})->with([
    'a legal hold' => ['legal_hold', fn (User $user, Person $person) => LegalHold::factory()->create(['person_id' => $person->id])],
    'a copy that is being made' => ['export_open', fn (User $user, Person $person) => ErasureFixtures::exportJob($person, $user, 'queued')],
    'the last who can keep a child' => ['last_adult', function (User $user, Person $person): void {
        // Another adult could keep the child when the date came near, and is locked out now.
        [$other, $otherPerson] = PeopleFixtures::patient('Karim Ali');
        $group = PeopleFixtures::group($person);
        PeopleFixtures::adult($group, $otherPerson);
        PeopleFixtures::dependant($group);
        $other->refresh()->forceFill(['status' => 'locked'])->save();
    }],
    'a part that is not built' => ['unhandled_person_identities', function (User $user, Person $person): void {
        DB::table('person_identities')->insert(['person_id' => $person->id, 'address_enc' => 'x']);
        DeletionFixtures::everythingIsBuilt('person_identities.person_id');
    }],
]);

it('stops when the login is locked, and leaves it locked', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = ErasureFixtures::due($this->clock, $person);
    $user->refresh()->forceFill(['status' => 'locked'])->save();

    dueJob(new EraseDuePersonJob($request->id));

    expect(dueState($request)['stopped_by'])->toBe('account_locked')
        ->and($user->refresh()->status)->toBe('locked');
});

it('erases no child on the word of an adult who is out of the family: it stops, says why, and stays off for the parent who can keep it', function (string $moment): void {
    [$father, , $group, $child] = RightsFixtures::family();
    [$aunt, $auntPerson] = PeopleFixtures::patient('Salma Khatun');
    $member = PeopleFixtures::adult($group, $auntPerson);
    $request = $moment === 'before the last notice'
        ? DeletionFixtures::off($child, $aunt)
        : ErasureFixtures::due($this->clock, $child, $aunt, [$father->id, $aunt->id]);
    $member->forceFill(['left_at' => now()])->save();
    if ($moment === 'before the last notice') {
        $this->clock->advance('54 days');
    }
    dueHour(11);

    // The run of this hour, and every run of the two days after it, the look of 10:00 included.
    for ($hours = 0; $hours < 48; $hours++) {
        dueRun((11 + $hours) % 24);
        $this->clock->advance('1 hour');
    }

    expect(dueErased($child))->toBeFalse()
        ->and($child->display_name)->toBe('Tuni')
        ->and($request->refresh()->status)->toBe('switched_off')
        ->and($request->stopped_by)->toBe('requester_not_entitled')
        ->and($request->stopped_at)->not->toBeNull()
        ->and(DB::table('deletion_logs')->where('person_id', $child->id)->count())->toBe(0)
        ->and(AccessFixtures::notices($this->ops, 'accounts.deletion_stopped'))->toBe(1)
        ->and(AccessFixtures::audits('deletion.stopped'))->toHaveCount(1)
        ->and(array_map(fn (User $user): string => $user->id, app(DeletionChecks::class)->keepers($child->id)))->toBe([$father->id])
        ->and(AccessFixtures::texts((string) $father->phone_enc, 'accounts.dependant_deletion_last_notice'))->toBe([]);
})->with(['before the last notice', 'at the end']);

it('stops when other adults are left in a family and none of them can hold it', function (Closure $arrange): void {
    [, $person] = PeopleFixtures::patient('Rahima Begum');
    $group = PeopleFixtures::group($person);
    $arrange($group);
    $request = ErasureFixtures::due($this->clock, $person);

    dueJob(new EraseDuePersonJob($request->id));

    expect(dueErased($person))->toBeFalse()
        ->and(dueState($request)['stopped_by'])->toBe('family_without_holder')
        ->and($group->refresh()->holder_user_id)->toBe($person->user_id);
})->with([
    'the other one holds a family of their own' => [function ($group): void {
        [, $other] = PeopleFixtures::patient('Karim Ali');
        PeopleFixtures::group($other);
        PeopleFixtures::adult($group, $other);
    }],
    'the other one is switched off too' => [function ($group): void {
        [, $other] = PeopleFixtures::patient('Karim Ali');
        PeopleFixtures::adult($group, $other);
        DeletionFixtures::off($other);
    }],
]);

it('never gives a child to an adult the family did not let manage it', function (): void {
    [, $person] = PeopleFixtures::patient('Rahima Begum');
    $group = PeopleFixtures::group($person);
    [, $first] = PeopleFixtures::patient('Early Guest');
    [$manager, $second] = PeopleFixtures::patient('Karim Ali');
    PeopleFixtures::adult($group, $first, manages: false)->forceFill(['joined_at' => now()->subYear()])->save();
    PeopleFixtures::adult($group, $second);
    PeopleFixtures::dependant($group);
    $request = ErasureFixtures::due($this->clock, $person);

    dueJob(new EraseDuePersonJob($request->id));

    expect(dueErased($person))->toBeTrue()
        ->and($group->refresh()->holder_user_id)->toBe($manager->id)
        ->and((bool) FamilyMember::query()->where('person_id', $first->id)->sole()->can_manage_dependants)->toBeFalse();
});

// ---- a notice that no longer counts ----

it('takes back a notice that went to a number they lost or a login that was locked since, and erases nobody', function (string $event): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = ErasureFixtures::due($this->clock, $person);
    dueEvent($user, $event);

    dueJob(new EraseDuePersonJob($request->id));

    $audit = AccessFixtures::audits('deletion.last_notice_void');
    expect(dueErased($person))->toBeFalse()
        ->and(dueState($request))->toBe(DUE_NO_NOTICE)
        ->and($request->last_notice_to)->toBeNull()
        // The trail says why there will be a second notice.
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->subject_id)->toBe($request->id)
        ->and(json_decode((string) $audit[0]->before, true)['last_notice_at'])->not->toBeNull()
        ->and(json_decode((string) $audit[0]->after, true))->toBe(['last_notice_at' => null]);
})->with(['phone_changed', 'account_locked']);

it('takes no notice of an older change of the number, nor of a sign-in', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    dueEvent($user, 'phone_changed');
    $request = ErasureFixtures::due($this->clock, $person);
    dueEvent($user, 'pin_ok');

    dueJob(new EraseDuePersonJob($request->id));

    expect(dueErased($person))->toBeTrue();
});

it('counts a notice about a child only when every parent who can keep it now got it and could act on it', function (Closure $arrange, bool $erased): void {
    [$father, , $group, $child] = RightsFixtures::family();
    [$mother, $motherPerson] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult($group, $motherPerson);
    $request = ErasureFixtures::due($this->clock, $child, $father, $arrange($father, $mother));
    if (! $erased && $request->last_notice_to === [$father->id, $mother->id]) {
        dueEvent($mother, 'phone_changed');
    }

    dueJob(new EraseDuePersonJob($request->id));

    expect(dueErased($child))->toBe($erased)
        ->and($request->refresh()->last_notice_at === null)->toBe(! $erased);
})->with([
    'both got it' => [fn (User $father, User $mother): array => [$mother->id, $father->id], true],
    'one can act again and did not get it' => [fn (User $father, User $mother): array => [$father->id], false],
    'one has a new number since' => [fn (User $father, User $mother): array => [$father->id, $mother->id], false],
]);

it('asks for a removed child whether a former manager is back who did not hear of it', function (): void {
    [$father, , $group, $child] = RightsFixtures::family();
    RightsFixtures::remove($father, $group, $child);
    $this->clock->advance('31 days');
    $father->refresh()->forceFill(['status' => 'locked'])->save();
    $request = ErasureFixtures::due($this->clock, $child->refresh(), $this->ops, [], ['origin' => 'operations']);
    $father->forceFill(['status' => 'active'])->save();

    dueJob(new EraseDuePersonJob($request->id));

    expect(dueErased($child))->toBeFalse()->and(dueState($request))->toBe(DUE_NO_NOTICE);
});

// ---- the last notice ----

it('sends the last notice 7 days before the end, not a second earlier, and stores who got it', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $phone = (string) $user->phone_enc;
    $request = DeletionFixtures::off($person);
    $end = $request->erase_after;
    $this->clock->set($end->subDays(7)->subSecond());
    dueJob(new SendDeletionNoticeJob($request->id));
    expect(AccessFixtures::texts($phone, 'accounts.deletion_last_notice'))->toBe([]);

    $this->clock->advance('1 second');
    dueJob(new SendDeletionNoticeJob($request->id));

    $request->refresh();
    $audit = AccessFixtures::audits('deletion.last_notice_sent');
    expect(AccessFixtures::texts($phone, 'accounts.deletion_last_notice'))->toHaveCount(1)
        ->and($request->last_notice_at?->equalTo($this->clock->now()))->toBeTrue()
        ->and($request->last_notice_to)->toBe([$user->id])
        ->and($request->erase_after?->equalTo($end))->toBeTrue()
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->before.$audit[0]->after.$audit[0]->reason)->not->toContain($person->display_name);
});

it('gives 7 full days after a late notice, and never fewer than were promised', function (): void {
    [, $person] = PeopleFixtures::patient();
    $request = DeletionFixtures::off($person);
    $this->clock->set($request->erase_after->addDays(3));

    dueJob(new SendDeletionNoticeJob($request->id));

    $end = $request->refresh()->erase_after;
    expect($end?->toIso8601String())->toBe($this->clock->now()->addHours(6)->startOfDay()->addDays(8)->subHours(6)->subSecond()->toIso8601String());
    $this->clock->set($end);
    dueJob(new EraseDuePersonJob($request->id));
    expect(dueErased($person))->toBeFalse();
});

it('tells every parent of a child, in the app and by text, and stores both', function (): void {
    [$father, , $group, $child] = RightsFixtures::family();
    [$mother, $motherPerson] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult($group, $motherPerson);
    $request = DeletionFixtures::off($child, $father);
    $this->clock->advance('54 days');

    dueJob(new SendDeletionNoticeJob($request->id));

    $both = [$father->id, $mother->id];
    sort($both);
    foreach ([$father, $mother] as $parent) {
        expect(AccessFixtures::texts((string) $parent->phone_enc, 'accounts.dependant_deletion_last_notice'))->toHaveCount(1)
            ->and(AccessFixtures::notices($parent, 'accounts.dependant_deletion_last_notice'))->toBe(1);
    }
    expect($request->refresh()->last_notice_to)->toBe($both);
});

it('sends no second notice for the same date', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = DeletionFixtures::off($person);
    $this->clock->advance('54 days');

    dueJob(new SendDeletionNoticeJob($request->id));
    dueJob(new SendDeletionNoticeJob($request->id));

    expect(AccessFixtures::texts((string) $user->phone_enc, 'accounts.deletion_last_notice'))->toHaveCount(1);
});

it('names no date in a text while something stands in the way: it stops with that word', function (string $word, Closure $arrange): void {
    [$father, , , $child] = RightsFixtures::family();
    $request = DeletionFixtures::off($child, $father);
    $arrange($father, $child);
    $this->clock->advance('54 days');

    dueJob(new SendDeletionNoticeJob($request->id));

    expect(dueState($request))->toBe(['status' => 'switched_off', 'stopped_by' => $word, 'notice' => false])
        ->and(AccessFixtures::texts((string) $father->phone_enc, 'accounts.dependant_deletion_last_notice'))->toBe([]);
})->with([
    'a legal hold' => ['legal_hold', fn (User $father, Person $child) => LegalHold::factory()->create(['person_id' => $child->id])],
    'nobody who can keep it: locked' => ['no_manager', fn (User $father, Person $child) => $father->refresh()->forceFill(['status' => 'locked'])->save()],
    'nobody who can keep it: an open number move' => ['no_manager', fn (User $father, Person $child) => MoveFixtures::request($father)],
]);

/** The job of every minute until the last try of a text is over. */
function dueTriesOver(): void
{
    foreach (range(1, 15) as $_) {
        test()->clock->advance('1 minute');
        MessageFixtures::minute();
    }
}

/** The people of a child whose texts go to a service. @return array{0: User, 1: User, 2: Person} father, mother, child */
function dueParents(): array
{
    [$father, , $group, $child] = RightsFixtures::family();
    [$mother, $motherPerson] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult($group, $motherPerson);
    DB::table('persons')->where('id', $child->id)->update(['is_sample' => false]);

    return [$father, $mother, $child->refresh()];
}

it('stops and records nothing when no text can be sent, before or in the middle', function (bool $known): void {
    [, $person] = PeopleFixtures::patient();
    $request = DeletionFixtures::off($person);
    $end = $request->erase_after;
    $this->clock->advance('54 days');
    if ($known) {
        app()->instance(SmsGateway::class, new NoSmsGateway);
    } else {
        FakeSmsGateway::bind()->says(SmsAnswer::refused('no_connection'));
    }

    dueJob(new SendDeletionNoticeJob($request->id));
    if (! $known) {
        // Nothing is decided while the text is still tried.
        expect(dueState($request))->toBe(DUE_NO_NOTICE);
        dueTriesOver();
        dueJob(new SendDeletionNoticeJob($request->id));
    }

    expect(dueState($request))->toBe(['status' => 'switched_off', 'stopped_by' => $known ? 'sms_unavailable' : 'failed', 'notice' => false])
        ->and($request->erase_after?->equalTo($end))->toBeTrue();
})->with(['there is no service' => [true], 'the service refuses it' => [false]]);

it('records the notice with the moment of the text when it left only at a later try, and sends no second one', function (SmsAnswer $first, int $handed): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = DeletionFixtures::off($person);
    $this->clock->advance('54 days');
    $sms = FakeSmsGateway::bind()->says($first, SmsAnswer::accepted('T-2'));
    dueJob(new SendDeletionNoticeJob($request->id));
    expect(dueState($request))->toBe(DUE_NO_NOTICE);
    dueTriesOver();
    $claimed = MessageLog::query()->where('template_key', 'accounts.deletion_last_notice')->sole()->claimed_at;

    $this->clock->advance('45 minutes');
    dueJob(new SendDeletionNoticeJob($request->id));
    dueJob(new SendDeletionNoticeJob($request->id));

    expect(dueState($request))->toBe(DUE_WAITS)
        ->and($request->last_notice_at?->equalTo($claimed))->toBeTrue()
        ->and($request->last_notice_to)->toBe([$user->id])
        ->and($sms->handed)->toHaveCount($handed);
})->with(['after a clear no' => [SmsAnswer::refused('no_credit'), 2], 'after "later"' => [SmsAnswer::later(5), 2], 'after silence' => [SmsAnswer::unknown(), 2]]);

it('counts the full days from the text when the step after it came a day later', function (): void {
    [, $person] = PeopleFixtures::patient();
    $request = DeletionFixtures::off($person);
    $end = $request->erase_after;
    // The first day of the notice: the text of today still names the promised day.
    $this->clock->set($end->subDays(7)->addSecond());
    $dates = app(DeletionDates::class)->afterNotice($end, $this->clock->now());
    app(DeletionNotices::class)->textLastNotice($request, User::query()->findOrFail($request->requested_by), $dates);

    $this->clock->advance('1 day');
    dueJob(new SendDeletionNoticeJob($request->id));

    expect($request->refresh()->erase_after?->equalTo($dates))->toBeTrue()
        ->and(AccessFixtures::texts((string) User::query()->findOrFail($request->requested_by)->phone_enc, 'accounts.deletion_last_notice'))->toHaveCount(1);
});

it('asks every parent when the text to one of them fails, records nothing and stops with one word', function (bool $first): void {
    [$father, $mother, $child] = dueParents();
    $parents = [(string) $father->phone_enc, (string) $mother->phone_enc];
    $request = DeletionFixtures::off($child, $father);
    $end = $request->erase_after;
    $this->clock->advance('54 days');
    $broken = $parents[$first ? 0 : 1];
    $sms = FakeSmsGateway::bind()->says(fn (SmsMessage $message): SmsAnswer => $message->to === $broken ? SmsAnswer::refused('wrong_number') : SmsAnswer::accepted('T-1'));

    dueJob(new SendDeletionNoticeJob($request->id));
    dueTriesOver();
    dueJob(new SendDeletionNoticeJob($request->id));
    // A stopped request is left alone.
    dueJob(new SendDeletionNoticeJob($request->id));

    expect(array_count_values($sms->numbers()))->toEqualCanonicalizing([$parents[$first ? 0 : 1] => 4, $parents[$first ? 1 : 0] => 1])
        ->and(dueState($request))->toBe(['status' => 'switched_off', 'stopped_by' => 'failed', 'notice' => false])
        ->and($request->erase_after?->equalTo($end))->toBeTrue()
        ->and(AccessFixtures::notices($father, 'accounts.dependant_deletion_last_notice'))->toBe(0)
        ->and(AccessFixtures::notices($this->ops, 'accounts.deletion_stopped'))->toBe(1);
})->with(['the first fails' => [true], 'the second fails' => [false]]);

it('gives up on a last notice after three mornings and leaves it to staff, and the parent who got it hears it once', function (): void {
    [$father, $mother, $child] = dueParents();
    $broken = (string) $mother->phone_enc;
    $sms = FakeSmsGateway::bind()->says(fn (SmsMessage $message): SmsAnswer => $message->to === $broken ? SmsAnswer::refused('wrong_number') : SmsAnswer::accepted('T-1'));
    $request = DeletionFixtures::off($child, $father);
    $this->clock->advance('54 days');

    for ($day = 0; $day < 10; $day++) {
        foreach ([10, 11] as $hour) {
            dueHour($hour);
            dueRun($hour);
            dueTriesOver();
        }
        $this->clock->advance('1 day');
    }

    $toFather = count(array_filter($sms->numbers(), fn (string $to): bool => $to === (string) $father->phone_enc));
    expect($toFather)->toBe(1)
        ->and(dueState($request))->toBe(['status' => 'switched_off', 'stopped_by' => 'notice_failed', 'notice' => false])
        ->and(dueErased($child))->toBeFalse()
        ->and(AccessFixtures::notices($this->ops, 'accounts.deletion_stopped'))->toBe(3);
});

it('counts the failures of this wait only: after an undo and a new accept the notice is tried again', function (): void {
    [, $person] = PeopleFixtures::patient();
    $request = DeletionFixtures::off($person);
    foreach ([1, 2] as $time) {
        $this->clock->advance('1 minute');
        app(FailedDeletion::class)->mark($request->id);
        expect(dueState($request)['stopped_by'])->toBe('failed');
        dueJob(new LookAgainAtStoppedDeletionsJob);
        expect(dueState($request)['stopped_by'])->toBeNull();
    }
    // A new accept writes a new day (the trigger lets nobody move it while the request is switched off).
    $this->clock->advance('1 minute');
    $request->forceFill(['status' => 'in_progress', 'accepted_by' => null, 'switched_off_at' => null, 'erase_after' => null])->save();
    $request->forceFill(['status' => 'switched_off', 'accepted_by' => $this->ops->id, 'switched_off_at' => $this->clock->now(), 'erase_after' => $this->clock->now()->addDays(60)])->save();

    app(FailedDeletion::class)->mark($request->id);
    expect(dueState($request)['stopped_by'])->toBe('failed');
});

it('records nothing for a person who came back or was stopped while the text went out', function (Closure $meanwhile): void {
    [, $person] = PeopleFixtures::patient();
    $request = DeletionFixtures::off($person);
    $this->clock->advance('54 days');
    FakeSmsGateway::bind()->says(function () use ($meanwhile, $request): SmsAnswer {
        $meanwhile($request->refresh());

        return SmsAnswer::accepted('T-1');
    });

    dueJob(new SendDeletionNoticeJob($request->id));

    expect($request->refresh()->last_notice_at)->toBeNull()
        ->and($request->last_notice_to)->toBeNull();
})->with([
    'kept' => [function (DataRightsRequest $request): void {
        $request->forceFill(['status' => 'cancelled'])->save();
        User::query()->where('status', 'closed')->sole()->forceFill(['status' => 'active', 'closed_at' => null])->save();
    }],
    'stopped' => [fn (DataRightsRequest $request) => $request->forceFill(['stopped_at' => now(), 'stopped_by' => 'legal_hold'])->save()],
    'another date' => [fn (DataRightsRequest $request) => $request->forceFill(['erase_after' => $request->erase_after->addDay()])->save()],
]);

it('holds no lock and no transaction of its own while the text goes out', function (): void {
    [, $person] = PeopleFixtures::patient();
    $request = DeletionFixtures::off($person);
    $this->clock->advance('54 days');
    $outside = DB::transactionLevel();
    $sms = FakeSmsGateway::bind();

    dueJob(new SendDeletionNoticeJob($request->id));

    expect($sms->levels)->toBe([$outside]);
});

// ---- the hourly run ----

it('queues the notices and the erasures that are due, each once, and nothing else', function (): void {
    dueHour(11);
    $make = fn (): Person => PeopleFixtures::patient()[1];
    $erase = ErasureFixtures::due($this->clock, $make());
    $stopped = ErasureFixtures::due($this->clock, $make());
    $stopped->forceFill(['stopped_at' => now(), 'stopped_by' => 'legal_hold'])->save();
    $back = ErasureFixtures::due($this->clock, $make());
    $back->forceFill(['status' => 'cancelled'])->save();
    User::query()->findOrFail($back->requested_by)->forceFill(['status' => 'active', 'closed_at' => null])->save();
    $notice = DeletionFixtures::off($make());
    $this->clock->advance('54 days');
    $early = DeletionFixtures::off($make());
    $waits = DeletionFixtures::off($make());
    $waits->forceFill(['last_notice_at' => now(), 'last_notice_to' => [$waits->requested_by]])->save();
    Queue::fake();

    dueJob(new RunDueDeletionsJob);

    expect(Queue::pushed(EraseDuePersonJob::class)->pluck('requestId')->all())->toBe([$erase->id])
        ->and(Queue::pushed(SendDeletionNoticeJob::class)->pluck('requestId')->all())->toBe([$notice->id])
        ->and($early->refresh()->last_notice_at)->toBeNull();
});

it('takes at most 500 of each a run, the oldest date first, and stopped ones do not fill them', function (): void {
    dueHour(11);
    [$user] = PeopleFixtures::patient();
    $staff = AccessFixtures::staff(['ADM'], 'Admin One');
    $at = now()->format('Y-m-d H:i:s.uP');
    // Dependants without a family: the choice of the run reads only the requests.
    DB::statement("INSERT INTO persons (id, display_name, sex, birth_date, preferred_language, completeness_pct, created_by)
        SELECT uuidv7(), 'Crowd '||n, 'female', '2020-01-01', 'bn', 0, ? FROM generate_series(1, 503) n", [$user->id]);
    DB::statement("INSERT INTO data_rights_requests (id, person_id, requested_by, type, status, due_at, accepted_by, switched_off_at, erase_after, stopped_at, stopped_by)
        SELECT uuidv7(), p.id, ?, 'deletion', 'switched_off', now(), ?, ?::timestamptz - interval '100 days',
               ?::timestamptz - make_interval(days => split_part(p.display_name, ' ', 2)::int % 80),
               CASE WHEN p.display_name IN ('Crowd 79', 'Crowd 159') THEN ?::timestamptz END, CASE WHEN p.display_name IN ('Crowd 79', 'Crowd 159') THEN 'legal_hold' END
        FROM persons p WHERE p.display_name LIKE 'Crowd %'", [$user->id, $staff->id, $at, $at, $at]);
    Queue::fake();

    dueJob(new RunDueDeletionsJob);

    $pushed = Queue::pushed(SendDeletionNoticeJob::class)->pluck('requestId')->all();
    $dates = DB::table('data_rights_requests')->whereIn('id', $pushed)->pluck('erase_after', 'id');
    $inOrder = array_map(fn (string $id): string => (string) $dates[$id], $pushed);
    $sorted = $inOrder;
    sort($sorted);
    $left = DB::table('data_rights_requests')->whereNotIn('id', $pushed)->whereNull('stopped_at')->pluck('erase_after');
    expect($pushed)->toHaveCount(500)
        ->and($inOrder)->toBe($sorted)
        ->and($left)->toHaveCount(1)
        ->and((string) $left[0] >= end($sorted))->toBeTrue();
});

it('goes the whole way by itself: notice, seven days, erased', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $phone = (string) $user->phone_enc;
    $request = DeletionFixtures::off($person);
    for ($day = 0; $day < 70 && $request->refresh()->status !== 'done'; $day++) {
        $this->clock->advance('1 day');
        dueHour(11);
        dueJob(new RunDueDeletionsJob);
    }

    expect(dueErased($person))->toBeTrue()
        ->and($request->closed_at?->greaterThan($request->erase_after))->toBeTrue()
        ->and($request->closed_at?->diffInDays($request->last_notice_at, true))->toBeGreaterThan(6.0)
        ->and($request->closed_at?->diffInDays($request->switched_off_at, true))->toBeGreaterThan(60.0)
        ->and(AccessFixtures::texts($phone, 'accounts.deletion_last_notice'))->toHaveCount(1);
});

/*
 * plan-WP-25: retention.accounts.years_after_close has no rule of its own. This is why: an account is closed only by a deletion, and the
 * hourly run ends every one of them after its wait, long before that year; one under a legal hold when the hold is over.
 */
it('erases every account that is closed, each within its wait, and one under a legal hold when the hold is over', function (): void {
    // The tables kept by month (audit log, notices) have months for a while ahead only.
    SmallAccount::aside(fn () => app(Partitions::class)->ensureAll(6));
    $people = array_map(fn (): array => PeopleFixtures::patient(), range(1, 4));
    foreach ($people as [, $person]) {
        DeletionFixtures::off($person);
    }
    $hold = LegalHold::factory()->create(['person_id' => $people[0][1]->id]);
    $closed = fn (): array => User::query()->where('status', 'closed')->orderBy('id')->pluck('id')->all();
    expect($closed())->toHaveCount(4);
    $live = function (int $days): void {
        for ($day = 0; $day < $days; $day++) {
            $this->clock->advance('1 day');
            dueHour(10);
            dueRun(10);
            dueHour(11);
            dueRun(11);
        }
    };

    $live(75);
    expect($closed())->toBe([$people[0][0]->id])->and(dueErased($people[0][1]))->toBeFalse();
    $live(30);
    expect($closed())->toBe([$people[0][0]->id]);

    $hold->forceFill(['released_by' => $hold->placed_by, 'released_at' => now(), 'release_reason' => 'The court order was lifted'])->save();
    $live(9);
    expect($closed())->toBe([])->and(dueErased($people[0][1]))->toBeTrue();
});

// ---- stopped, and on again ----

it('looks at a stopped request in its own run of 10:00 only, and starts again with a new notice and full days', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = ErasureFixtures::due($this->clock, $person);
    $hold = LegalHold::factory()->create(['person_id' => $person->id]);
    dueJob(new EraseDuePersonJob($request->id));
    $hold->forceFill(['released_by' => $hold->placed_by, 'released_at' => now(), 'release_reason' => 'The court order was lifted'])->save();

    $this->clock->advance('1 day');
    dueHour(11);
    dueRun(11);
    expect(dueState($request)['stopped_by'])->toBe('legal_hold');

    dueHour(10);
    dueRun(10);

    // The look resumes it, and the run after it sends the new notice.
    $request->refresh();
    expect(dueErased($person))->toBeFalse()
        ->and([$request->stopped_at, $request->stopped_by])->toBe([null, null])
        ->and($request->last_notice_at?->equalTo($this->clock->now()))->toBeTrue()
        ->and($request->erase_after?->greaterThan($this->clock->now()->addDays(7)))->toBeTrue()
        ->and(AccessFixtures::texts((string) $user->phone_enc, 'accounts.deletion_last_notice'))->toHaveCount(1)
        ->and(AccessFixtures::audits('deletion.resumed'))->toHaveCount(1);
});

it('changes the word when another thing stands in the way now, and tells staff of the new one', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = ErasureFixtures::due($this->clock, $person);
    $hold = LegalHold::factory()->create(['person_id' => $person->id]);
    dueJob(new EraseDuePersonJob($request->id));
    $hold->forceFill(['released_by' => $hold->placed_by, 'released_at' => now(), 'release_reason' => 'The court order was lifted'])->save();
    ErasureFixtures::exportJob($person, $user, 'queued');

    dueRun(10);
    dueRun(10);

    expect(dueState($request)['stopped_by'])->toBe('export_open')
        ->and(AccessFixtures::notices($this->ops, 'accounts.deletion_stopped'))->toBe(2);
});

it('marks a request that failed three times, tells staff, and tries it again the next morning on the same notice', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = ErasureFixtures::due($this->clock, $person);
    $notice = $request->last_notice_at;

    (new EraseDuePersonJob($request->id))->failed(new RuntimeException('the database went away'));
    expect(dueState($request))->toBe(['status' => 'switched_off', 'stopped_by' => 'failed', 'notice' => true])
        ->and(AccessFixtures::notices($this->ops, 'accounts.deletion_stopped'))->toBe(1);

    dueHour(10);
    dueRun(10);

    expect(dueErased($person))->toBeTrue()
        ->and([$request->refresh()->status, $request->stopped_at, $request->stopped_by])->toBe(['done', null, null])
        ->and($request->last_notice_at?->equalTo($notice))->toBeTrue()
        ->and(AccessFixtures::texts((string) $user->phone_enc, 'accounts.deletion_last_notice'))->toBe([]);
});

it('looks at the stopped ones however late the queue is, one job a request', function (): void {
    $make = function (string $word): DataRightsRequest {
        $request = DeletionFixtures::off(PeopleFixtures::patient()[1]);
        $request->forceFill(['stopped_at' => now(), 'stopped_by' => $word])->save();

        return $request;
    };
    [$one, $two] = [$make('export_open'), $make('export_open')];
    $waits = DeletionFixtures::off(PeopleFixtures::patient()[1]);
    Queue::fake();
    dueJob(new LookAgainAtStoppedDeletionsJob);
    $pushed = Queue::pushed(LookAgainAtStoppedDeletionsJob::class);
    expect($pushed->pluck('requestId')->all())->toEqualCanonicalizing([$one->id, $two->id])
        ->and($pushed->pluck('requestId')->all())->not->toContain($waits->id)
        ->and($pushed[0]->queue)->toBe('maintenance')
        ->and($pushed[0]->tries)->toBe(3);

    // The queue was two hours behind: the look does not ask the clock.
    dueHour(12);
    dueJob($pushed[0]);
    expect([$one->refresh()->stopped_by, $two->refresh()->stopped_by])->toEqualCanonicalizing([null, 'export_open']);
});

it('marks a failed request also when the locks are what failed, and reports that', function (string $job): void {
    Exceptions::fake();
    [$user, $person] = PeopleFixtures::patient();
    $request = ErasureFixtures::due($this->clock, $person);
    DB::listen(function (QueryExecuted $query) use ($user): void {
        if (preg_match('/^UPDATE users SET updated_at = updated_at/i', $query->sql) === 1 && in_array($user->id, $query->bindings, true)) {
            throw new RuntimeException('a lock was not given');
        }
    });

    (new $job($request->id))->failed(new RuntimeException('a lock was not given'));

    expect(dueState($request))->toBe(['status' => 'switched_off', 'stopped_by' => 'failed', 'notice' => true])
        ->and(AccessFixtures::notices($this->ops, 'accounts.deletion_stopped'))->toBe(1)
        ->and(AccessFixtures::audits('deletion.stopped'))->toHaveCount(1);
    Exceptions::assertReported(fn (RuntimeException $failed): bool => $failed->getMessage() === 'a lock was not given');
})->with([EraseDuePersonJob::class, SendDeletionNoticeJob::class]);

it('marks nothing as failed that has ended or is stopped for another reason', function (): void {
    [, $person] = PeopleFixtures::patient();
    $done = ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));
    (new EraseDuePersonJob($done->id))->failed(null);

    [, $other] = PeopleFixtures::patient();
    $held = ErasureFixtures::due($this->clock, $other);
    $held->forceFill(['stopped_at' => now(), 'stopped_by' => 'legal_hold'])->save();
    (new SendDeletionNoticeJob($held->id))->failed(null);

    expect($done->refresh()->stopped_by)->toBeNull()
        ->and($held->refresh()->stopped_by)->toBe('legal_hold');
});

it('is started by the job alone: no route and no other class of the app calls the end', function (): void {
    $callers = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $file) {
        $code = (string) file_get_contents((string) $file);
        foreach (['RunDeletion', 'EraseAccount', 'EraseDependant'] as $class) {
            if (str_contains($code, 'use App\Modules\Accounts\Actions\DataRights\\'.$class.';')) {
                $callers[$class][] = $file->getFilename();
            }
        }
    }

    expect($callers)->toBe(['RunDeletion' => ['EraseDuePersonJob.php']])
        ->and(class_exists(EraseAccount::class))->toBeTrue();
});
