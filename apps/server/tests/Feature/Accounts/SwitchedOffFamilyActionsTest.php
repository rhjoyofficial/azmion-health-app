<?php

declare(strict_types=1);

use App\Core\Notify\Models\MessageLog;
use App\Models\User;
use App\Modules\Accounts\Actions\Caregivers\EndCaregiverLink;
use App\Modules\Accounts\Actions\Family\LeaveFamily;
use App\Modules\Accounts\Actions\Family\RemoveDependant;
use App\Modules\Accounts\Actions\Family\RemoveFamilyAdult;
use App\Modules\Accounts\Actions\Family\TransferHolder;
use App\Modules\Accounts\Jobs\ExpireCaregiverLinksJob;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AskerRight;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\Scope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decisions 16, 33 and 51 (CR-28): what the family and caregiver Actions do while a deletion waits. Nobody is put
 * out of the family before they could keep a child, a child switched off a moment before is not removed, a switched-off adult
 * takes over no family, a switched-off number gets no text, and the caregiver paths lock logins before links, as an erasure does.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** A holder, a second adult and a child. @return array{0: User, 1: User, 2: FamilyGroup, 3: Person, 4: FamilyMember, 5: Person} */
function sofaFamily(bool $manages = true): array
{
    [$holder, $karim] = PeopleFixtures::patient('Karim Ali');
    [$adult, $salma] = PeopleFixtures::patient('Salma Khatun');
    $group = PeopleFixtures::group($karim);
    $member = PeopleFixtures::adult($group, $salma, $manages);

    return [$holder, $adult, $group, PeopleFixtures::dependant($group), $member, $salma];
}

/** @return list<string> the statements that lock a login or touch a caregiver link, in order: "user <id>" or "link" */
function sofaLocks(Closure $work): array
{
    $seen = [];
    DB::listen(function (QueryExecuted $query) use (&$seen): void {
        if (preg_match('/^UPDATE users SET updated_at = updated_at WHERE id = \?/i', $query->sql) === 1) {
            $seen[] = 'user '.$query->bindings[0];
        } elseif (preg_match('/^(update "caregiver_links"|select .* from "caregiver_links" .* for update)/i', $query->sql) === 1) {
            $seen[] = 'link';
        }
    });
    $work();

    return $seen;
}

it('keeps an adult who manages dependants in the family while the deletion of one of them waits', function (string $status): void {
    [$holder, $adult, $group, $child, $member] = sofaFamily();
    if ($status === 'switched_off') {
        DeletionFixtures::off($child, $holder);
    } else {
        DataRightsRequest::factory()->create(['person_id' => $child->id, 'requested_by' => $holder->id, 'type' => 'deletion', 'status' => $status]);
    }
    PeopleFixtures::web($holder);

    $answer = PeopleFixtures::form('delete', "/app/family/{$group->id}/members/{$member->id}", [], '/app/family')->assertStatus(303);

    expect(PeopleFixtures::errors($answer))->toHaveKey('form')
        ->and(AccessFixtures::problem(fn () => app(RemoveFamilyAdult::class)->handle($holder, $group->id, $member->id)))->toBe('deletion_waiting')
        ->and($member->refresh()->left_at)->toBeNull()
        ->and(AccessFixtures::notices($adult, 'accounts.family_member_removed'))->toBe(0);
})->with(['received', 'in_progress', 'waiting_patient', 'switched_off']);

it('lets the holder remove an adult when no deletion waits that this adult could stop', function (string $case): void {
    [$holder, $adult, $group, $child, $member, $salma] = sofaFamily(manages: $case !== 'who manages nobody');
    match ($case) {
        'who manages nobody' => DeletionFixtures::asked($child, $holder),
        'after it was cancelled' => DataRightsRequest::factory()->create(['person_id' => $child->id, 'requested_by' => $holder->id, 'type' => 'deletion', 'status' => 'cancelled', 'closed_at' => CarbonImmutable::now()]),
        'while an export waits' => DataRightsRequest::factory()->create(['person_id' => $child->id, 'requested_by' => $holder->id, 'type' => 'export']),
        'who is switched off' => DeletionFixtures::off($salma),
        'another family waits' => DeletionFixtures::asked(PeopleFixtures::dependant(PeopleFixtures::group(PeopleFixtures::patient('Other')[1])), $adult),
    };

    app(RemoveFamilyAdult::class)->handle($holder, $group->id, $member->id);

    expect($member->refresh()->left_at)->not->toBeNull();
})->with(['who manages nobody', 'after it was cancelled', 'while an export waits', 'who is switched off', 'another family waits']);

it('protects nobody by the deletion they asked for themself: the removal cancels it while it is open (review RW8F0, L4)', function (string $status): void {
    [$holder, $adult, $group, $child, $member] = sofaFamily();
    $request = DataRightsRequest::factory()->create(['person_id' => $child->id, 'requested_by' => $adult->id, 'type' => 'deletion', 'status' => $status]);
    // The history names whoever is signed in.
    PeopleFixtures::web($holder);

    app(RemoveFamilyAdult::class)->handle($holder, $group->id, $member->id);

    $audit = AccessFixtures::audits('data_request.cancelled');
    expect($member->refresh()->left_at)->not->toBeNull()
        ->and($request->refresh()->status)->toBe('cancelled')
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->subject_id)->toBe($request->id)
        ->and($audit[0]->actor_user_id)->toBe($holder->id)
        ->and($audit[0]->reason)->toBe('requester_without_right')
        ->and(AccessFixtures::notices($adult, 'accounts.data_request_closed'))->toBe(1)
        ->and(AccessFixtures::notices($holder, 'accounts.data_request_unfinished'))->toBe(1);
})->with(['received', 'in_progress', 'waiting_patient']);

it('leaves an accepted deletion as it is when the adult who asked for it is removed: the holder can keep the child, and nothing is erased on it', function (): void {
    [$holder, $adult, $group, $child, $member] = sofaFamily();
    $request = DeletionFixtures::off($child, $adult);
    $was = $request->only(['status', 'erase_after', 'switched_off_at', 'accepted_by', 'requested_by']);

    app(RemoveFamilyAdult::class)->handle($holder, $group->id, $member->id);
    app()->forgetScopedInstances();

    expect($member->refresh()->left_at)->not->toBeNull()
        ->and($request->refresh()->only(array_keys($was)))->toEqual($was)
        ->and(app(PersonAccess::class)->basis($holder, $child->id, Scope::SwitchedOffRecord))->toBe(PersonBasis::FamilyManager)
        ->and(app(PersonAccess::class)->basis($adult, $child->id, Scope::SwitchedOffRecord))->toBeNull()
        // Whoever asked has no right any more, so the run stops: a removed adult's word erases no child.
        ->and(app(DataRequests::class)->askerRight($request))->toBe(AskerRight::Lost);
});

it('still keeps the adult while the deletion of another child waits that somebody else asked for', function (string $by): void {
    [$holder, $adult, $group, $child, $member] = sofaFamily();
    [$third, $thirdPerson] = PeopleFixtures::patient('Rafiq Ali');
    PeopleFixtures::adult($group, $thirdPerson);
    DeletionFixtures::asked($child, $adult);
    DeletionFixtures::asked(PeopleFixtures::dependant($group, 'Mina'), $by === 'the holder' ? $holder : $third);

    expect(AccessFixtures::problem(fn () => app(RemoveFamilyAdult::class)->handle($holder, $group->id, $member->id)))->toBe('deletion_waiting')
        ->and($member->refresh()->left_at)->toBeNull()
        ->and(DataRightsRequest::query()->where('status', 'in_progress')->count())->toBe(2);
})->with(['the holder', 'a third adult']);

it('does not remove a child that was switched off between the question and the locks', function (): void {
    [$holder, , $group, $child] = sofaFamily();
    PeopleFixtures::web($holder, stepUp: true);
    DeletionFixtures::steppedUp();
    $done = false;
    DB::listen(function (QueryExecuted $query) use (&$done, $child, $holder): void {
        // The accept committed while this removal waited for the family row.
        if (! $done && str_starts_with($query->sql, 'UPDATE family_groups SET updated_at')) {
            $done = true;
            DataRightsRequest::factory()->switchedOff()->create(['person_id' => $child->id, 'requested_by' => $holder->id]);
        }
    });

    expect(fn () => app(RemoveDependant::class)->handle($holder, $group->id, $child->id))->toThrow(NotFoundHttpException::class)
        ->and($done)->toBeTrue()
        ->and($child->refresh()->deleted_at)->toBeNull();
});

it('hands no family to an adult who is switched off', function (): void {
    [$holder, , $group, , $member, $salma] = sofaFamily();
    DeletionFixtures::off($salma);
    PeopleFixtures::web($holder, stepUp: true);
    DeletionFixtures::steppedUp();

    expect(AccessFixtures::problem(fn () => app(TransferHolder::class)->handle($holder, $group->id, $member->id)))->toBe('member_holds_family')
        ->and($group->refresh()->holder_user_id)->toBe($holder->id)
        ->and($member->refresh()->member_role)->toBe('adult');
});

it('keeps the last adult in use with the dependants, whoever else is switched off', function (): void {
    [$holder, $adult, $group] = sofaFamily();
    DeletionFixtures::off(Person::query()->where('user_id', $holder->id)->sole());

    expect(AccessFixtures::problem(fn () => app(LeaveFamily::class)->handle($adult, $group->id)))->toBe('last_adult_with_dependants');
});

it('sends no text to a switched-off number, lets the notice wait in the app, and answers the inviter as always', function (): void {
    [$holder, $karim] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($karim);
    [$known] = PeopleFixtures::patient('In use');
    [$off, $person] = PeopleFixtures::patient('Switched off');
    DeletionFixtures::off($person);
    $props = [];

    foreach ([$known, $off] as $user) {
        PeopleFixtures::web($holder, stepUp: true);
        PeopleFixtures::form('post', "/app/family/{$group->id}/invitations", ['phone' => (string) $user->phone_enc, 'confirmed' => true, 'relationship' => 'spouse'], '/app/family/invite')
            ->assertStatus(303)->assertSessionHasNoErrors();
        [, $page] = PeopleFixtures::page('/app/family/invite');
        $props[] = [strlen((string) $page['issuedCode']), array_keys($page['pending'][0]), array_keys($page)];
    }

    expect($props[1])->toBe($props[0])
        ->and(AccessFixtures::texts((string) $known->phone_enc, 'accounts.invitation_received'))->toHaveCount(1)
        // Its row is the count of the notices; it was not handed over.
        ->and(MessageLog::query()->where('user_id', $off->id)->where('template_key', 'accounts.invitation_received')->pluck('reason', 'status')->all())->toBe(['skipped' => 'switched_off'])
        ->and(AccountInvitation::query()->whereNotNull('sms_sent_at')->count())->toBe(1)
        ->and(AccessFixtures::notices($off, 'accounts.invitation_received'))->toBe(1)
        ->and(AccountInvitation::query()->where('status', 'pending')->count())->toBe(2);
});

it('locks the two logins of a caregiver link in id order before the link, when a side ends it and when its time is over', function (string $how): void {
    [$owner, $rahima] = PeopleFixtures::patient('Rahima Begum');
    [$caregiver, $own] = PeopleFixtures::patient('Nasrin Akter');
    $link = CaregiverLink::factory()->active()->create([
        'person_id' => $rahima->id, 'caregiver_user_id' => $caregiver->id, 'invited_by' => $owner->id, 'valid_until' => CarbonImmutable::now()->addDay(),
    ]);
    PeopleFixtures::sync($own);
    $logins = [$owner->id, $caregiver->id];
    sort($logins);

    if ($how === 'ended') {
        $seen = sofaLocks(fn () => app(EndCaregiverLink::class)->handle($caregiver, $link->id));
    } else {
        $this->clock->advance('2 days');
        $seen = sofaLocks(fn () => app()->call([new ExpireCaregiverLinksJob, 'handle']));
    }

    expect(array_slice($seen, 0, 3))->toBe(["user {$logins[0]}", "user {$logins[1]}", 'link'])
        ->and($link->refresh()->status)->toBe($how === 'ended' ? 'revoked' : 'expired');
})->with(['ended', 'expired']);

it('locks only the caregiver of a dependant, who has no login', function (): void {
    [$holder, , , $child] = sofaFamily();
    [$caregiver, $own] = PeopleFixtures::patient('Nasrin Akter');
    $link = CaregiverLink::factory()->active()->create(['person_id' => $child->id, 'caregiver_user_id' => $caregiver->id, 'invited_by' => $holder->id]);
    PeopleFixtures::sync($own);

    $seen = sofaLocks(fn () => app(EndCaregiverLink::class)->handle($holder, $link->id));

    expect(array_slice($seen, 0, 2))->toBe(["user {$caregiver->id}", 'link']);
});
