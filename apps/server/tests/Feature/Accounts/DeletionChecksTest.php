<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureBlocker;
use App\Core\DataRights\PersonDataMap;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\Notify\Sms\NoSmsGateway;
use App\Core\Notify\Sms\SmsGateway;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\DeletionChecks;
use App\Modules\Accounts\Support\DeletionStop;
use App\Modules\Accounts\Support\ExportJobs;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * The one list of refusals (plan-WP-08 decision 33), asked by the accept, by the last notice and by the end: every row of
 * its table at each of the three, the word the page answers with and the word that is stored. Nothing here changes a row.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::staff(['ADM'], 'Admin One');
    DeletionFixtures::everythingIsBuilt();
});

/** What the list says at one of the three moments: [refusal, stopped_by, blockers], or null. */
function dckAsk(string $moment, DataRightsRequest $request, ?User $admin = null): ?array
{
    app()->forgetScopedInstances();
    $checks = app(DeletionChecks::class);
    // Asked as RunDeletion and the desk ask: inside the transaction that acts on the answer.
    $stop = DB::transaction(fn (): ?DeletionStop => match ($moment) {
        'accept' => $checks->atAccept($request->refresh(), $admin ?? test()->admin),
        'notice' => $checks->atNotice($request->refresh()),
        'end' => $checks->atEnd($request->refresh()),
    });

    return $stop === null ? null : [$stop->refusal, $stop->stoppedBy, $stop->blockers];
}

/** The same case as a request that waits for the accept, and as one that is switched off. */
function dckRequest(string $moment, Person $person, User $askedBy, array $row = []): DataRightsRequest
{
    return $moment === 'accept' ? DeletionFixtures::asked($person, $askedBy, $row) : DeletionFixtures::off($person, $askedBy, $row);
}

/** A tagged blocker of a later module. */
function dckBlocker(?string $word): void
{
    app()->bind('dck.blocker', fn (): ErasureBlocker => new class($word) implements ErasureBlocker
    {
        public function __construct(private readonly ?string $word) {}

        public function blocks(string $personId): ?string
        {
            return $this->word;
        }
    });
    app()->tag(['dck.blocker'], PersonDataRegistry::BLOCKERS);
}

const DCK_ALL = ['accept', 'notice', 'end'];

it('lets a clean request pass at every moment: an adult alone, and a dependant with a manager', function (string $moment): void {
    [$user, $person] = PeopleFixtures::patient();
    [$holder, , , $child] = RightsFixtures::family();

    expect(dckAsk($moment, dckRequest($moment, $person, $user)))->toBeNull()
        ->and(dckAsk($moment, dckRequest($moment, $child, $holder)))->toBeNull();
})->with(DCK_ALL);

it('refuses at the accept what is not open any more, and does nothing at the end with what is not switched off', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    foreach (['cancelled', 'refused', 'done'] as $status) {
        expect(dckAsk('accept', DeletionFixtures::asked($person, $user, ['status' => $status])))->toBe(['request_cancelled', null, []], $status);
    }
    foreach (['received', 'in_progress', 'waiting_patient', 'cancelled'] as $status) {
        $request = DeletionFixtures::asked($person, $user, ['status' => $status]);
        expect(dckAsk('end', $request))->toBe(['request_cancelled', null, []], $status)
            ->and(dckAsk('notice', $request))->toBe(['request_cancelled', null, []], $status);
        DB::table('data_rights_requests')->where('id', $request->id)->delete();
    }
    [$other, $otherPerson] = PeopleFixtures::patient();
    expect(dckAsk('accept', DeletionFixtures::off($otherPerson, $other)))->toBe(['request_cancelled', null, []]);
});

it('refuses a request that is no deletion, and outside a transaction', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $export = DeletionFixtures::asked($person, $user, ['type' => 'export']);

    $deletion = (clone $export)->forceFill(['type' => 'deletion']);

    expect(fn () => DB::transaction(fn () => app(DeletionChecks::class)->atAccept($export, test()->admin)))->toThrow(LogicException::class, 'only a deletion request')
        ->and(fn () => app(DeletionChecks::class)->atAccept($deletion, test()->admin))->toThrow(LogicException::class, 'asked under the locks of the transaction');
});

it('stops on a legal hold on the person or on a consult', function (string $moment): void {
    [$user, $person] = PeopleFixtures::patient();
    LegalHold::factory()->create(['person_id' => $person->id]);

    expect(dckAsk($moment, dckRequest($moment, $person, $user)))->toBe(['legal_hold', 'legal_hold', []]);
})->with(DCK_ALL);

it('stops for the last adult who can keep a family with dependants, a switched-off dependant included', function (string $moment): void {
    [$user, $person, $group, $child] = RightsFixtures::family();
    // The database switches nobody off who is the only adult in use (003090). Rafiq is one, and may keep nobody.
    PeopleFixtures::adult($group, PeopleFixtures::patient('Rafiq Ali')[1], manages: false);
    $request = dckRequest($moment, $person, $user);
    expect(dckAsk($moment, $request))->toBe(['last_adult_with_dependants', 'last_adult', []]);

    DeletionFixtures::off($child, $user);
    expect(dckAsk($moment, $request))->toBe(['last_adult_with_dependants', 'last_adult', []]);

    // An adult without the manage right, one who is off or whose login is locked cannot keep the child.
    [$salma, $salmaPerson] = PeopleFixtures::patient('Salma Khatun');
    $member = PeopleFixtures::adult($group, $salmaPerson, manages: false);
    expect(dckAsk($moment, $request))->toBe(['last_adult_with_dependants', 'last_adult', []]);
    $member->forceFill(['can_manage_dependants' => true])->save();
    DB::table('users')->where('id', $salma->id)->update(['status' => 'locked']);
    expect(dckAsk($moment, $request))->toBe(['last_adult_with_dependants', 'last_adult', []]);
    DB::table('users')->where('id', $salma->id)->update(['status' => 'active']);
    expect(dckAsk($moment, $request))->toBeNull();
    DeletionFixtures::off($salmaPerson);
    expect(dckAsk($moment, $request))->toBe(['last_adult_with_dependants', 'last_adult', []]);
})->with(DCK_ALL);

// Review RW8F1, L3: the page named the child then, and the accept went through; nobody could have pressed Keep.
it('stops for the last adult while the other one has an open number move', function (string $moment): void {
    [$user, $person, $group] = RightsFixtures::family();
    [$salma, $own] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult($group, $own);
    $request = dckRequest($moment, $person, $user);
    expect(dckAsk($moment, $request))->toBeNull();

    PhoneChangeRequest::factory()->support()->create(['user_id' => $salma->id]);
    expect(dckAsk($moment, $request))->toBe(['last_adult_with_dependants', 'last_adult', []]);

    DB::table('phone_change_requests')->where('user_id', $salma->id)->delete();
    expect(dckAsk($moment, $request))->toBeNull();
})->with(DCK_ALL);

it('stops for a holder whose family nobody left in it can take over, until an adult is there who can', function (string $moment): void {
    [$user, $person] = PeopleFixtures::patient();
    $group = PeopleFixtures::group($person);
    $request = dckRequest($moment, $person, $user);
    // Alone in it: the family ends with them.
    expect(dckAsk($moment, $request))->toBeNull();

    [, $karim] = PeopleFixtures::patient('Karim Ali');
    PeopleFixtures::group($karim);
    PeopleFixtures::adult($group, $karim);
    expect(dckAsk($moment, $request))->toBe(['family_without_holder', 'family_without_holder', []]);

    [$salma, $salmaPerson] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult($group, $salmaPerson);
    expect(dckAsk($moment, $request))->toBeNull();
    DB::table('users')->where('id', $salma->id)->update(['status' => 'locked']);
    expect(dckAsk($moment, $request))->toBe(['family_without_holder', 'family_without_holder', []]);
})->with(DCK_ALL);

it('lets the last adult go when nobody depends on the family any more', function (string $moment): void {
    [$user, $person, $group, $child] = RightsFixtures::family();
    RightsFixtures::remove($user, $group, $child);

    expect(dckAsk($moment, dckRequest($moment, $person, $user)))->toBeNull();
})->with(DCK_ALL);

// Asked at the accept alone: the database lets nobody reach the later moments in this state (003090).
it('stops for the last adult in use also when they may not manage, and passes when another adult is back', function (): void {
    [$user, $person, $group] = RightsFixtures::family();
    [$salma, $own] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult($group, $own, manages: false);
    $request = DeletionFixtures::asked($own, $salma);
    expect(dckAsk('accept', $request))->toBeNull();

    $holder = DeletionFixtures::off($person, $user);
    expect(dckAsk('accept', $request))->toBe(['last_adult_with_dependants', 'last_adult', []]);

    $holder->forceFill(['status' => 'cancelled'])->save();
    DB::table('users')->where('id', $user->id)->update(['status' => 'active', 'closed_at' => null]);
    expect(dckAsk('accept', $request))->toBeNull();
});

it('stops on the word of every blocker, and stores the first', function (string $moment): void {
    [$user, $person] = PeopleFixtures::patient();
    dckBlocker('open_wallet_balance');

    expect(dckAsk($moment, dckRequest($moment, $person, $user)))->toBe(['erasure_blocked', 'open_wallet_balance', ['open_wallet_balance']]);
})->with(DCK_ALL);

it('stops while a part of the system that holds data of the person cannot erase it yet, and passes when it holds none', function (string $moment): void {
    DeletionFixtures::everythingIsBuilt('persons.id', 'person_allergies.person_id');
    [$user, $person] = PeopleFixtures::patient();

    expect(dckAsk($moment, dckRequest($moment, $person, $user)))->toBe(['erasure_blocked', 'unhandled_persons', ['unhandled_persons']]);
})->with(DCK_ALL);

it('erases nobody with the map of today: every deletion is refused until group F2 has built its part', function (string $moment): void {
    app()->instance(PersonDataMap::class, new PersonDataMap);
    [$user, $person] = PeopleFixtures::patient();

    expect(dckAsk($moment, dckRequest($moment, $person, $user))[0] ?? null)->toBe('erasure_blocked');
})->with(DCK_ALL)->skip(fn (): bool => (new PersonDataMap)->row('persons.id')['implemented'] ?? false, 'the person sections are built');

it('stops when the person accepted the terms again after a withdrawal, and tells the accept to cancel the request', function (string $moment): void {
    [$user, $person] = PeopleFixtures::patient();
    $this->clock->advance('1 minute');
    FlowsFixtures::consent($user, $person->id, 'withdrawn');
    $request = dckRequest($moment, $person, $user, ['origin' => 'consent_withdrawal']);
    expect(dckAsk($moment, $request))->toBeNull();

    $this->clock->advance('1 minute');
    FlowsFixtures::consent($user, $person->id);
    expect(dckAsk($moment, $request))->toBe(['request_cancelled', 'consent_given', []]);

    // A deletion the person asked for by itself is not taken back by a consent.
    [$other, $otherPerson] = PeopleFixtures::patient();
    expect(dckAsk($moment, dckRequest($moment, $otherPerson, $other)))->toBeNull();
})->with(DCK_ALL);

it('says at the accept that the request is to be cancelled, only for a consent given again', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = DeletionFixtures::asked($person, $user, ['origin' => 'consent_withdrawal']);
    $stop = DB::transaction(fn (): ?DeletionStop => app(DeletionChecks::class)->atAccept($request, test()->admin));
    expect($stop)->toBeInstanceOf(DeletionStop::class)->and($stop?->cancelsRequest)->toBeTrue();

    [$other, $otherPerson] = PeopleFixtures::patient();
    $gone = DeletionFixtures::asked($otherPerson, $other, ['status' => 'cancelled']);
    expect(DB::transaction(fn (): ?DeletionStop => app(DeletionChecks::class)->atAccept($gone, test()->admin))?->cancelsRequest)->toBeFalse();
});

it('stops while the family can still bring a removed dependant back, with the date, and passes after it', function (string $moment): void {
    [$holder, , $group, $child] = RightsFixtures::family();
    $request = dckRequest($moment, $child, $holder, ['origin' => 'operations', 'requested_by' => AccessFixtures::staff(['OPS'])->id]);
    DB::table('family_members')->where('person_id', $child->id)->update(['left_at' => CarbonImmutable::now()]);
    DB::table('persons')->where('id', $child->id)->update(['deleted_at' => CarbonImmutable::now()]);

    expect(dckAsk($moment, $request))->toBe(['dependant_restorable', 'dependant_restorable', []]);
    app()->forgetScopedInstances();
    $stop = DB::transaction(fn (): ?DeletionStop => $moment === 'accept' ? app(DeletionChecks::class)->atAccept($request, test()->admin) : app(DeletionChecks::class)->atEnd($request));
    expect($stop?->until?->isSameSecond(CarbonImmutable::now()->addDays(30)))->toBeTrue();

    test()->clock->advance('31 days');
    expect(dckAsk($moment, $request))->toBeNull()
        ->and($group->exists)->toBeTrue();
})->with(DCK_ALL);

it('stops while an export of the person waits, runs or can be fetched, and passes when it ended', function (string $moment): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = dckRequest($moment, $person, $user);
    $job = app(ExportJobs::class)->queue($person->id, $user->id);
    $set = fn (array $row) => DB::table('export_jobs')->where('id', $job)->update($row);

    expect(dckAsk($moment, $request))->toBe(['export_open', 'export_open', []]);
    $set(['status' => 'running']);
    expect(dckAsk($moment, $request))->toBe(['export_open', 'export_open', []]);
    $set(['status' => 'ready', 'expires_at' => CarbonImmutable::now()->addHour()]);
    expect(dckAsk($moment, $request))->toBe(['export_open', 'export_open', []]);
    test()->clock->advance('2 hours');
    expect(dckAsk($moment, $request))->toBeNull();
    $set(['status' => 'expired']);
    expect(dckAsk($moment, $request))->toBeNull();
})->with(DCK_ALL);

it('stops while the login is locked', function (string $moment): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = dckRequest($moment, $person, $user);
    DB::table('users')->where('id', $user->id)->update(['status' => 'locked']);

    expect(dckAsk($moment, $request))->toBe(['account_locked', 'account_locked', []]);
})->with(DCK_ALL);

it('stops while a support number move of the person is open', function (string $moment, string $status, bool $stops): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = dckRequest($moment, $person, $user);
    PhoneChangeRequest::factory()->support()->create(['user_id' => $user->id, 'status' => $status] + match ($status) {
        'verified' => ['checked_at' => CarbonImmutable::now(), 'checked_by' => AccessFixtures::staff()->id, 'face_matched' => true, 'old_number_answer' => 'knows'],
        'rejected' => ['new_phone_enc' => null],
        default => [],
    });

    expect(dckAsk($moment, $request))->toBe($stops ? ['number_move_open', 'number_move_open', []] : null);
})->with(DCK_ALL)->with([['pending', true], ['verified', true], ['rejected', false]]);

it('stops for a dependant without a manager who can keep the record: locked, off or with an open number move', function (string $moment): void {
    [$holder, , , $child] = RightsFixtures::family();
    $request = dckRequest($moment, $child, $holder);
    PhoneChangeRequest::factory()->support()->create(['user_id' => $holder->id]);
    expect(dckAsk($moment, $request))->toBe(['no_manager', 'no_manager', []]);

    DB::table('phone_change_requests')->where('user_id', $holder->id)->delete();
    DB::table('users')->where('id', $holder->id)->update(['status' => 'locked']);
    expect(dckAsk($moment, $request))->toBe(['no_manager', 'no_manager', []]);
})->with(DCK_ALL);

it('stops when the one who asked is not the person or a manager any more', function (string $moment): void {
    [$holder, , $group, $child] = RightsFixtures::family();
    [$salma, $salmaPerson] = PeopleFixtures::patient('Salma Khatun');
    $member = PeopleFixtures::adult($group, $salmaPerson);
    $request = dckRequest($moment, $child, $salma);
    expect(dckAsk($moment, $request))->toBeNull();

    $member->forceFill(['can_manage_dependants' => false])->save();
    expect(dckAsk($moment, $request))->toBe(['requester_not_entitled', 'requester_not_entitled', []])
        ->and($holder->exists)->toBeTrue();
})->with(DCK_ALL);

// Review RW8F1, M2 (ii): switched off is not out of the family.
it('waits at the accept while the one who asked is switched off, and says so', function (): void {
    [, , $group, $child] = RightsFixtures::family();
    [$salma, $own] = PeopleFixtures::patient('Salma Khatun');
    $member = PeopleFixtures::adult($group, $own);
    $request = DeletionFixtures::asked($child, $salma);
    $wait = DeletionFixtures::off($own, $salma);
    expect(dckAsk('accept', $request))->toBe(['requester_switched_off', null, []]);

    $member->forceFill(['can_manage_dependants' => false])->save();
    expect(dckAsk('accept', $request))->toBe(['requester_not_entitled', 'requester_not_entitled', []]);

    $member->forceFill(['can_manage_dependants' => true])->save();
    $wait->forceFill(['status' => 'cancelled'])->save();
    DB::table('users')->where('id', $salma->id)->update(['status' => 'active', 'closed_at' => null]);
    expect(dckAsk('accept', $request))->toBeNull();
});

// Review RW8F1, M2 (i): the child of somebody who goes too is not left switched off for good.
it('goes on with a child who is switched off while the one who asked is switched off too, as long as somebody can keep it', function (string $moment, string $end): void {
    [$holder, , $group, $child] = RightsFixtures::family();
    [$salma, $own] = PeopleFixtures::patient('Salma Khatun');
    $member = PeopleFixtures::adult($group, $own);
    $request = DeletionFixtures::off($child, $salma);
    $wait = DeletionFixtures::off($own, $salma);
    expect(dckAsk($moment, $request))->toBeNull();

    if ($end === 'nobody can keep it now') {
        PhoneChangeRequest::factory()->support()->create(['user_id' => $holder->id]);
        expect(dckAsk($moment, $request))->toBe(['no_manager', 'no_manager', []]);

        return;
    }
    if ($end === 'out of the family') {
        $member->forceFill(['left_at' => CarbonImmutable::now()])->save();
    } else {
        $wait->forceFill(['status' => 'cancelled'])->save();
        DB::table('users')->where('id', $salma->id)->update(['status' => 'erased', 'phone_enc' => null, 'phone_hash' => null, 'email' => null,
            'pin_hash' => null, 'erased_at' => CarbonImmutable::now(), 'closed_at' => null]);
    }
    expect(dckAsk($moment, $request))->toBe(['requester_not_entitled', 'requester_not_entitled', []]);
})->with(['notice', 'end'])->with(['nobody can keep it now', 'out of the family', 'erased']);

it('stops without a text service at the accept and at the last notice, never at the end', function (string $moment, bool $stops): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = dckRequest($moment, $person, $user);
    app()->instance(SmsGateway::class, new NoSmsGateway);

    expect(dckAsk($moment, $request))->toBe($stops ? ['sms_unavailable', 'sms_unavailable', []] : null);
})->with([['accept', true], ['notice', true], ['end', false]]);

it('refuses the admin who opened the request for operations, and nobody else', function (): void {
    [, , , $child] = RightsFixtures::family();
    DB::table('family_members')->where('person_id', $child->id)->update(['left_at' => CarbonImmutable::now()->subDays(40), 'joined_at' => CarbonImmutable::now()->subDays(50)]);
    DB::table('persons')->where('id', $child->id)->update(['deleted_at' => CarbonImmutable::now()->subDays(40)]);
    $request = DeletionFixtures::asked($child, $this->admin, ['origin' => 'operations']);

    expect(dckAsk('accept', $request))->toBe(['same_person', null, []])
        ->and(dckAsk('accept', $request, AccessFixtures::staff(['ADM'], 'Admin Two')))->toBeNull();
});

// Lead's decision after review RW8F1: four eyes, as for a number move (MoveDecision::refuseOwnNumber).
it('refuses the admin whose own patient account it is, or who asked for it as a patient, and nobody else', function (string $case): void {
    [$holder, , $group, $child] = RightsFixtures::family();
    [$salma, $own] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult($group, $own);
    [$request, $whose] = $case === 'the own account' ? [DeletionFixtures::asked($own, $salma), $salma] : [DeletionFixtures::asked($child, $holder), $holder];
    expect(dckAsk('accept', $request))->toBeNull();

    $this->admin->forceFill(['phone_enc' => $whose->phone_enc, 'phone_hash' => $whose->phone_hash])->save();
    expect(dckAsk('accept', $request))->toBe(['own_deletion_request', null, []])
        ->and(dckAsk('accept', $request, AccessFixtures::staff(['ADM'], 'Admin Two')))->toBeNull();
})->with(['the own account', 'asked for a child']);

it('writes nothing: a question asked at every moment leaves the request, the person and the login as they were', function (string $moment): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = dckRequest($moment, $person, $user);
    // The whole row as text from the database: a bytea column comes to PHP as a stream, which json_encode refuses.
    $rows = fn (): string => implode('|', array_map(fn (array $row): string => (string) DB::table($row[0])->where('id', $row[1])->selectRaw("to_jsonb({$row[0]}.*)::text AS whole")->value('whole'), [
        ['data_rights_requests', $request->id], ['persons', $person->id], ['users', $user->id],
    ])).'|'.DB::table('audit_logs')->count().'|'.DB::table('deletion_logs')->count();
    $before = $rows();
    dckAsk($moment, $request);
    DB::table('users')->where('id', $user->id)->update(['status' => 'locked']);
    $locked = $rows();
    dckAsk($moment, $request);

    expect($rows())->toBe($locked)->and($before)->toContain($request->id)->toContain($person->id)->toContain($user->id);
})->with(DCK_ALL);
