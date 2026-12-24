<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\Consent\DeletionOfWithdrawal;
use App\Modules\Accounts\Actions\Consent\DeletionOnWithdrawal;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\DeletionFixtures;
use Tests\Support\OwnMoveFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * The rest of WithdrawConsentTest, with the real request behind the seam (plan-WP-08 decision 24, part F3): withdrawing the
 * required tick opens a deletion request or uses the open one again, and giving the tick back cancels only the request that
 * the withdrawal opened. And the data rights page, which says before the asking that a family must be handed over first.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

function dowWithdraw(User $by, Person $person): TestResponse
{
    PeopleFixtures::web($by->refresh(), stepUp: true);

    return PeopleFixtures::form('post', "/app/people/{$person->id}/consents/signup_required/withdraw");
}

/** Gives the required tick again: on the own gate, or as a manager for a dependant. */
function dowGive(User $by, Person $person): TestResponse
{
    PeopleFixtures::web($by->refresh());
    $url = $person->user_id === $by->id ? '/app/consent/renew' : "/app/people/{$person->id}/consents/renew";

    return PeopleFixtures::form('post', $url, ['ticks' => ['signup_required' => true], 'versions' => AccountsFlowsFixtures::versions(), 'shownLocale' => 'bn'], $url);
}

it('is what a withdrawal calls', function (): void {
    expect(app(DeletionOnWithdrawal::class))->toBeInstanceOf(DeletionOfWithdrawal::class);
});

it('opens one deletion request with its origin, and tells operations', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $staff = AccessFixtures::staff(['OPS']);

    dowWithdraw($user, $person)->assertStatus(303)->assertSessionHasNoErrors()->assertRedirect('/app/consent/renew');

    $request = DataRightsRequest::query()->sole();
    expect([$request->person_id, $request->requested_by, $request->type, $request->status, $request->getAttribute('origin')])->toBe([$person->id, $user->id, 'deletion', 'received', 'consent_withdrawal'])
        ->and(AccessFixtures::audits('data_request.created'))->toHaveCount(1)
        ->and(AccessFixtures::notices($staff, 'accounts.data_request_new'))->toBe(1);
    // The data rights stay reachable, and the request is there.
    PeopleFixtures::web($user->refresh());
    expect(PeopleFixtures::page('/app/account/data-rights')[1]['requests']['data'][0]['origin'])->toBe('consent_withdrawal');
});

it('takes the request back when the tick is given again, from every open state', function (string $status): void {
    [$user, $person] = PeopleFixtures::patient();
    dowWithdraw($user, $person)->assertSessionHasNoErrors();
    $request = DataRightsRequest::query()->sole();
    foreach (['received' => [], 'in_progress' => ['in_progress'], 'waiting_patient' => ['in_progress', 'waiting_patient']][$status] as $step) {
        $request->forceFill(['status' => $step, 'outcome_enc' => $step === 'waiting_patient' ? 'Please call us' : null])->save();
    }
    $this->clock->advance('1 minute');

    dowGive($user, $person)->assertRedirect();

    expect($request->refresh()->status)->toBe('cancelled')
        ->and(AccessFixtures::audits('data_request.cancelled'))->toHaveCount(1)
        ->and($user->refresh()->consent_check_due)->toBeFalse();
    // Withdrawn once more: a new request, for the old one is closed.
    $this->clock->advance('1 minute');
    dowWithdraw($user, $person)->assertSessionHasNoErrors();
    expect(DataRightsRequest::query()->where('status', 'received')->count())->toBe(1);
})->with(['received', 'in_progress', 'waiting_patient']);

it('uses the open request of the person again, unchanged, and leaves it open when the tick comes back', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $own = DeletionFixtures::asked($person, $user, ['status' => 'received']);
    $before = $own->getAttributes();

    dowWithdraw($user, $person)->assertStatus(303)->assertSessionHasNoErrors();
    expect(DataRightsRequest::query()->sole()->getAttributes())->toBe($before);

    $this->clock->advance('1 minute');
    dowGive($user, $person)->assertRedirect();
    expect($own->refresh()->status)->toBe('received');
});

it('does the same for a dependant: another manager hears it and may give the tick back', function (): void {
    [$holder, , $group, $child] = OwnMoveFixtures::family();
    [$salma] = OwnMoveFixtures::manager($group);

    dowWithdraw($holder, $child)->assertSessionHasNoErrors();
    $request = DataRightsRequest::query()->sole();
    expect([$request->person_id, $request->getAttribute('origin')])->toBe([$child->id, 'consent_withdrawal'])
        ->and(AccessFixtures::notices($salma, 'accounts.dependant_deletion_requested'))->toBe(1);
    $this->clock->advance('1 minute');

    dowGive($salma, $child)->assertSessionHasNoErrors();

    expect($request->refresh()->status)->toBe('cancelled')->and(AccessFixtures::notices($holder, 'accounts.data_request_updated'))->toBe(1);
});

it('never touches an accepted deletion: nobody withdraws for a switched-off child, and a cancel leaves it as it is', function (): void {
    [$holder, , , $child] = OwnMoveFixtures::family();
    $request = DeletionFixtures::off($child, $holder, ['origin' => 'consent_withdrawal']);

    dowWithdraw($holder, $child)->assertNotFound();
    app(DeletionOfWithdrawal::class)->cancel($holder, $child->id);

    expect(DataRightsRequest::query()->count())->toBe(1)->and($request->refresh()->status)->toBe('switched_off');
});

it('takes back nothing of another person, and nothing that is closed', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [$other, $second] = PeopleFixtures::patient('Other');
    dowWithdraw($other, $second)->assertSessionHasNoErrors();
    DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $user->id, 'type' => 'deletion', 'status' => 'cancelled', 'origin' => 'consent_withdrawal']);

    app(DeletionOfWithdrawal::class)->cancel($user, $person->id);

    expect(DataRightsRequest::query()->where('person_id', $second->id)->sole()->status)->toBe('received')
        ->and(AccessFixtures::audits('data_request.cancelled'))->toBe([]);
});

describe('the data rights page of a holder', function (): void {
    it('says before the asking that the family must be handed over, when no adult in it could take it', function (string $adult, bool $first): void {
        [$holder, , $group] = RightsFixtures::family();
        if ($adult !== 'none') {
            [$salma, $person] = PeopleFixtures::patient('Salma');
            PeopleFixtures::adult($group, $person, $adult !== 'no right');
            match ($adult) {
                'holds a family' => PeopleFixtures::group($person),
                'switched off' => DeletionFixtures::off($person, $salma),
                default => null,
            };
        }
        PeopleFixtures::web($holder);

        [$component, $props] = PeopleFixtures::page('/app/account/data-rights');

        expect(AccountsPagesContract::mismatches($component, $props))->toBe([])
            ->and($props['people'][0]['handOverFirst'])->toBe($first)
            ->and($props['people'][1])->not->toHaveKey('handOverFirst');
    })->with([
        'an adult who can take it' => ['can take it', false],
        'an adult who holds a family of their own' => ['holds a family', true],
        'an adult who may not manage the children' => ['no right', true],
        'an adult who is switched off' => ['switched off', true],
        // Then the child is what must be settled first (the two waits), not the family.
        'no other adult' => ['none', false],
    ]);
});

it('cancels once: a second call finds nothing', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    dowWithdraw($user, $person)->assertSessionHasNoErrors();

    app(DeletionOfWithdrawal::class)->cancel($user, $person->id);
    app(DeletionOfWithdrawal::class)->cancel($user, $person->id);

    expect(DataRightsRequest::query()->sole()->status)->toBe('cancelled')->and(AccessFixtures::audits('data_request.cancelled'))->toHaveCount(1);
});
