<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Partitions;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Accounts\Jobs\OwnAccountAgeJob;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\PeopleLists;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\Support\AuthProblem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\DeletionFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OwnMoveFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decision 38, the first half of the own-account move (part F3): the daily offer at the own-account age, the start
 * by a family manager, the waiting time when another manager exists (lead, 23 Dec 2026), and the cancel. The second half, the
 * accept by the young person, is OwnAccountMoveTest.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

function oasAgeJob(): void
{
    app()->forgetScopedInstances();
    app()->call([new OwnAccountAgeJob, 'handle']);
}

function oasSetting(string $key, int $value): void
{
    app(SettingsService::class)->asSystem()->set($key, $value, SettingScope::global(), 'Test');
}

describe('the daily offer', function (): void {
    it('offers a dependant at the age an own account once, to every manager who can sign in', function (): void {
        [$holder, , $group, $child] = OwnMoveFixtures::family();
        [$salma] = OwnMoveFixtures::manager($group);
        [$helper, $helperPerson] = PeopleFixtures::patient('Helper');
        PeopleFixtures::adult($group, $helperPerson, false);

        oasAgeJob();
        oasAgeJob();

        expect($child->refresh()->own_account_offer_at?->equalTo(CarbonImmutable::now()))->toBeTrue()
            ->and(AccessFixtures::notices($holder, 'accounts.own_account_offer'))->toBe(1)
            ->and(AccessFixtures::notices($salma, 'accounts.own_account_offer'))->toBe(1)
            ->and(AccessFixtures::notices($helper, 'accounts.own_account_offer'))->toBe(0);
    });

    it('counts the age on the Dhaka day, 29 February included', function (string $birth, int $age, string $now, bool $offered): void {
        oasSetting('accounts.own_account_age', $age);
        [, , , $child] = OwnMoveFixtures::family($birth);
        // From 18:00 UTC on it is the next day in Dhaka.
        $this->clock->set($now);
        app(Partitions::class)->ensureAll();

        oasAgeJob();

        expect($child->refresh()->own_account_offer_at !== null)->toBe($offered);
    })->with([
        'one minute before the birthday in Dhaka' => ['2011-01-20', 16, '2027-01-19 17:59:00', false],
        'the birthday has begun in Dhaka, not in UTC' => ['2011-01-20', 16, '2027-01-19 18:00:00', true],
        'born on 29 February, on 28 February of a year without one' => ['2012-02-29', 15, '2027-02-27 18:00:00', false],
        'born on 29 February, on 1 March of that year' => ['2012-02-29', 15, '2027-02-28 18:00:00', true],
    ]);

    it('skips a child whose deletion is open or accepted, somebody removed, and a child nobody can answer for now', function (string $why): void {
        [$holder, , $group, $child] = OwnMoveFixtures::family();
        match ($why) {
            'asked' => DeletionFixtures::asked($child, $holder),
            'off' => DeletionFixtures::off($child, $holder),
            'removed' => RightsFixtures::remove($holder, $group, $child),
            'locked' => DB::table('users')->where('id', $holder->id)->update(['status' => 'locked']),
        };

        oasAgeJob();

        // Nothing is marked, so the offer comes on the first day it can be read.
        expect($child->refresh()->own_account_offer_at)->toBeNull()
            ->and(AccessFixtures::notices($holder, 'accounts.own_account_offer'))->toBe(0);
    })->with(['asked', 'off', 'removed', 'locked']);

    it('goes on with the next one when a person cannot be offered it, reports that, and tries the run three times', function (): void {
        Exceptions::fake();
        [$holder, , $group, $first] = OwnMoveFixtures::family();
        $second = PeopleFixtures::dependant($group, 'Tuni', OwnMoveFixtures::BIRTH);
        expect($first->id < $second->id)->toBeTrue();
        Person::updating(fn (Person $person): bool => $person->id !== $first->id || throw new RuntimeException('this one cannot be written'));

        oasAgeJob();

        expect($first->refresh()->own_account_offer_at)->toBeNull()
            ->and($second->refresh()->own_account_offer_at)->not->toBeNull()
            ->and(AccessFixtures::notices($holder, 'accounts.own_account_offer'))->toBe(1)
            ->and((new OwnAccountAgeJob)->tries)->toBe(3)->and((new OwnAccountAgeJob)->backoff)->toBe([60, 300, 900]);
        Exceptions::assertReported(fn (RuntimeException $why): bool => $why->getMessage() === 'this one cannot be written');
    });

    it('shows the offer on the family page and the way to the move on the page of the child, to a manager only', function (): void {
        [$holder, , $group, $child] = OwnMoveFixtures::family();
        $young = PeopleFixtures::dependant($group, 'Tuni');
        [$helper, $helperPerson] = PeopleFixtures::patient('Helper');
        PeopleFixtures::adult($group, $helperPerson, false);
        oasAgeJob();
        $offered = function ($viewer) use ($child, $young): array {
            PeopleFixtures::web($viewer);
            [, $props] = PeopleFixtures::page('/app/family');
            $members = collect($props['groups'])->flatMap(fn (array $group): array => $group['members']);

            return [$members->firstWhere('personId', $child->id)['ownAccountOffered'], $members->firstWhere('personId', $young->id)['ownAccountOffered']];
        };

        expect($offered($holder))->toBe([true, false])->and($offered($helper))->toBe([false, false]);
        PeopleFixtures::web($holder);
        expect(PeopleFixtures::page("/app/people/{$child->id}")[1]['actions']['ownAccount'])->toBe("/app/people/{$child->id}/own-account")
            ->and(PeopleFixtures::page("/app/people/{$young->id}")[1]['actions']['ownAccount'])->toBeNull();
    });
});

describe('the page and the start', function (): void {
    it('opens the page for a manager of a dependant at the age, and for nobody else', function (): void {
        [$holder, $own, $group, $child] = OwnMoveFixtures::family();
        $small = PeopleFixtures::dependant($group, 'Tuni', '2011-01-16');
        PeopleFixtures::web($holder);

        [$component, $props] = PeopleFixtures::page("/app/people/{$child->id}/own-account");

        expect($component)->toBe('patient/account/own-account')
            ->and(AccountsPagesContract::mismatches($component, $props))->toBe([])
            ->and($props['person'])->toBe(['personId' => $child->id, 'name' => 'Farid'])
            ->and($props['ownAccountAge'])->toBe(16)
            ->and($props['waitDays'])->toBe(0)
            ->and($props['pending'])->toBeNull()
            ->and($props['actions'])->toBe(['start' => "/app/people/{$child->id}/own-account", 'back' => "/app/people/{$child->id}"]);
        // One day too young, and the own person.
        PeopleFixtures::visit("/app/people/{$small->id}/own-account")->assertNotFound();
        PeopleFixtures::visit("/app/people/{$own->id}/own-account")->assertNotFound();
        // A caregiver and a stranger read the same as for a child who is not there.
        foreach ([RightsFixtures::caregiver($child), PeopleFixtures::patient('Stranger')[0]] as $other) {
            PeopleFixtures::web($other);
            PeopleFixtures::visit("/app/people/{$child->id}/own-account")->assertNotFound();
        }
        [$parent, $parentPerson] = PeopleFixtures::patient('Another parent');
        PeopleFixtures::dependant(PeopleFixtures::group($parentPerson), 'Rafi');
        PeopleFixtures::web($parent->refresh());
        PeopleFixtures::visit("/app/people/{$child->id}/own-account")->assertNotFound();
    });

    it('starts a move: one row without a code, one text that says nothing, no wait for the only manager', function (): void {
        [$holder, , $group, $child] = OwnMoveFixtures::family();

        OwnMoveFixtures::start($holder, $child, '01812345678')->assertStatus(303)->assertSessionHasNoErrors();

        $move = OwnMoveFixtures::pending($child);
        expect([$move->kind, $move->family_group_id, $move->invited_by, $move->phone_last3, $move->relationship, $move->scopes])
            ->toBe(['own_account', $group->id, $holder->id, '678', null, null])
            ->and($move->invite_code_hash)->toBeNull()
            ->and($move->phone_hash)->toBe(BlindIndex::of(BlindIndex::PHONE, '+8801812345678'))
            ->and($move->expires_at->equalTo(CarbonImmutable::now()->addDays(7)))->toBeTrue()
            ->and(AccessFixtures::texts('+8801812345678', 'accounts.invitation_received'))->toHaveCount(1)
            ->and(AccessFixtures::texts('+8801812345678')[0])->not->toContain('Farid')->not->toContain('Karim')
            ->and(AccessFixtures::notices($holder, 'accounts.own_account_move_started'))->toBe(0)
            ->and(AccessFixtures::audits('invitation.created'))->toHaveCount(1);

        PeopleFixtures::web($holder);
        $props = PeopleFixtures::page("/app/people/{$child->id}/own-account")[1];
        expect($props['pending'])->toBe([
            'invitationId' => $move->id, 'phoneMasked' => '*******678', 'startedBy' => 'Karim Ali',
            'startedAt' => PeopleLists::iso($move->created_at), 'acceptFrom' => null, 'expiresAt' => PeopleLists::iso($move->expires_at),
            'cancelUrl' => "/app/people/{$child->id}/own-account/{$move->id}",
        ])->and($props['actions']['start'])->toBeNull();
    });

    it('asks the step-up, refuses in the cool-off, and takes only a confirmed Bangladesh number that is not the own one', function (): void {
        [$holder, , , $child] = OwnMoveFixtures::family();
        $url = "/app/people/{$child->id}/own-account";

        OwnMoveFixtures::start($holder, $child, '01812345678', stepUp: false)->assertSessionHas(AuthProblem::FLASH.'.code', 'step_up_required');
        PeopleFixtures::web($holder, stepUp: true);
        expect(array_keys(PeopleFixtures::errors(PeopleFixtures::form('post', $url, ['phone' => '01812345678'], $url))))->toBe(['confirmed'])
            ->and(array_keys(PeopleFixtures::errors(PeopleFixtures::form('post', $url, ['phone' => '+1 555 0100', 'confirmed' => true], $url))))->toBe(['phone'])
            ->and(array_keys(PeopleFixtures::errors(PeopleFixtures::form('post', $url, ['phone' => $holder->phone_enc, 'confirmed' => true], $url))))->toBe(['phone']);
        $holder->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHour()])->save();
        OwnMoveFixtures::start($holder->refresh(), $child, '01812345678')->assertSessionHas(AuthProblem::FLASH.'.code', 'cooloff_active');

        expect(AccountInvitation::query()->count())->toBe(0);
    });

    it('refuses to start under the age, and while the child or the manager who starts has a deletion that lives', function (string $why): void {
        [$holder, $own, , $child] = OwnMoveFixtures::family($why === 'too young' ? '2011-01-16' : OwnMoveFixtures::BIRTH);
        match ($why) {
            'child asked' => DeletionFixtures::asked($child, $holder),
            'starter asked' => DeletionFixtures::asked($own, $holder),
            default => null,
        };

        $answer = PeopleFixtures::api('POST', "/api/v1/profiles/{$child->id}/move-to-own-account", ['phone' => '01812345678', 'confirmed' => true], RightsFixtures::making($holder, stepUp: true));

        $answer->assertStatus(409)->assertJsonPath('code', 'own_account_move_refused');
        expect(AccountInvitation::query()->count())->toBe(0);
    })->with(['too young', 'child asked', 'starter asked']);

    it('answers 404 for a child who is switched off, and never names a legal hold', function (): void {
        [$holder, , , $child] = OwnMoveFixtures::family();
        LegalHold::factory()->create(['person_id' => $child->id]);
        OwnMoveFixtures::start($holder, $child, '01812345678')->assertStatus(303)->assertSessionHasNoErrors();

        DeletionFixtures::off($child, $holder);

        OwnMoveFixtures::start($holder, $child, '01812345679')->assertNotFound();
    });

    it('holds one waiting move for a child, whatever the number, until its time has passed', function (): void {
        [$holder, , $group, $child] = OwnMoveFixtures::family();
        OwnMoveFixtures::start($holder, $child, '01812345678')->assertSessionHasNoErrors();
        $first = OwnMoveFixtures::pending($child);

        $answer = PeopleFixtures::api('POST', "/api/v1/profiles/{$child->id}/move-to-own-account", ['phone' => '01812345679', 'confirmed' => true], RightsFixtures::making($holder, stepUp: true));
        $answer->assertStatus(409)->assertJsonPath('code', 'already_invited');

        $this->clock->advance('7 days');
        OwnMoveFixtures::start($holder, $child, '01812345679')->assertSessionHasNoErrors();
        expect($first->refresh()->status)->toBe('expired')->and(OwnMoveFixtures::pending($child)->phone_last3)->toBe('679')
            // It takes no place in the family.
            ->and(DB::table('account_invitations')->where('family_group_id', $group->id)->where('kind', 'family_adult')->count())->toBe(0);
    });

    it('starts from the app with the same rules', function (): void {
        [$holder, , , $child] = OwnMoveFixtures::family();
        $form = ['phone' => '01812345678', 'confirmed' => true];
        $url = "/api/v1/profiles/{$child->id}/move-to-own-account";

        PeopleFixtures::api('POST', $url, $form, PeopleFixtures::app($holder))->assertForbidden()->assertJsonPath('code', 'step_up_required');
        PeopleFixtures::api('POST', $url, $form, PeopleFixtures::app(PeopleFixtures::patient('Stranger')[0], stepUp: true))->assertNotFound();
        $answer = PeopleFixtures::api('POST', $url, $form, PeopleFixtures::app($holder, stepUp: true))->assertCreated();

        $move = OwnMoveFixtures::pending($child);
        expect($answer->json())->toBe(['id' => $move->id, 'phone_masked' => '*******678', 'accept_from' => null, 'expires_at' => PeopleLists::iso($move->expires_at)]);
    });

    it('counts a start like every other invitation', function (): void {
        [$holder, , , $child] = OwnMoveFixtures::family();
        $status = [];
        foreach (range(1, 12) as $try) {
            AccountInvitation::query()->where('status', 'pending')->update(['status' => 'cancelled']);
            $status[] = PeopleFixtures::api('POST', "/api/v1/profiles/{$child->id}/move-to-own-account", ['phone' => sprintf('018123456%02d', $try), 'confirmed' => true], RightsFixtures::making($holder, stepUp: true))->status();
        }

        expect($status[0])->toBe(201)->and($status)->toContain(429);
    });
});

describe('another manager', function (): void {
    it('hears at once who started the move, to which number, from which day it goes and how to stop it', function (): void {
        [$holder, , $group, $child] = OwnMoveFixtures::family();
        [$salma] = OwnMoveFixtures::manager($group);
        PeopleFixtures::web($holder);
        expect(PeopleFixtures::page("/app/people/{$child->id}/own-account")[1]['waitDays'])->toBe(3);

        OwnMoveFixtures::start($holder, $child, '01812345678')->assertSessionHasNoErrors();

        $move = OwnMoveFixtures::pending($child);
        $notice = PeopleFixtures::notice('accounts.own_account_move_started');
        expect($notice->user_id)->toBe($salma->id)->and($notice->person_id)->toBe($child->id)
            ->and($notice->body_enc)->toContain('Karim Ali')->toContain('Farid')->toContain('678')->toContain('18/01/2027')->not->toContain('1812345')
            // The days to accept count from the end of the wait.
            ->and($move->expires_at->equalTo(CarbonImmutable::now()->addDays(10)))->toBeTrue();
        PeopleFixtures::web($salma);
        $pending = PeopleFixtures::page("/app/people/{$child->id}/own-account")[1]['pending'];
        expect($pending['acceptFrom'])->toBe(PeopleLists::iso(CarbonImmutable::now()->addDays(3)))->and($pending['startedBy'])->toBe('Karim Ali');
    });

    it('stands for a wait also while locked or switched off, and not without the right to manage', function (string $how, bool $waits): void {
        [$holder, , $group, $child] = OwnMoveFixtures::family();
        [$salma, $person] = OwnMoveFixtures::manager($group);
        match ($how) {
            'locked' => DB::table('users')->where('id', $salma->id)->update(['status' => 'locked']),
            'switched off' => DeletionFixtures::off($person, $salma),
            'no right' => DB::table('family_members')->where('person_id', $person->id)->update(['can_manage_dependants' => false]),
            'left' => DB::table('family_members')->where('person_id', $person->id)->update(['left_at' => now()]),
        };

        OwnMoveFixtures::start($holder, $child, '01812345678')->assertSessionHasNoErrors();

        expect(OwnMoveFixtures::pending($child)->expires_at->equalTo(CarbonImmutable::now()->addDays($waits ? 10 : 7)))->toBeTrue();
    })->with(['locked' => ['locked', true], 'switched off' => ['switched off', true], 'no right' => ['no right', false], 'left' => ['left', false]]);

    it('follows accounts.own_account_wait_days, and 0 means no wait', function (int $days): void {
        oasSetting('accounts.own_account_wait_days', $days);
        [$holder, , $group, $child] = OwnMoveFixtures::family();
        OwnMoveFixtures::manager($group);

        OwnMoveFixtures::start($holder, $child, '01812345678')->assertSessionHasNoErrors();

        expect(OwnMoveFixtures::pending($child)->expires_at->equalTo(CarbonImmutable::now()->addDays($days + 7)))->toBeTrue()
            ->and(PeopleFixtures::page("/app/people/{$child->id}/own-account")[1]['waitDays'])->toBe($days);
    })->with([0, 5, 14]);

    it('cancels the move alone, without a step-up, also the one of somebody else; a second press reads that it ended', function (): void {
        [$holder, , $group, $child] = OwnMoveFixtures::family();
        [$salma] = OwnMoveFixtures::manager($group);
        OwnMoveFixtures::start($holder, $child, '01812345678')->assertSessionHasNoErrors();
        $move = OwnMoveFixtures::pending($child);
        $url = "/app/people/{$child->id}/own-account/{$move->id}";
        PeopleFixtures::web($salma);

        PeopleFixtures::form('delete', $url)->assertStatus(303)->assertSessionHasNoErrors();

        expect($move->refresh()->status)->toBe('cancelled')
            ->and(AccessFixtures::audits('invitation.cancelled'))->toHaveCount(1)
            ->and(AccessFixtures::audits('invitation.cancelled')[0]->actor_user_id)->toBe($salma->id);
        expect(array_keys(PeopleFixtures::errors(PeopleFixtures::form('delete', $url))))->toBe(['form']);
    });

    it('cancels nothing through another child, another kind of invitation, or without managing the child', function (): void {
        [$holder, $own, $group, $child] = OwnMoveFixtures::family();
        $sister = PeopleFixtures::dependant($group, 'Tuni');
        [$helper, $helperPerson] = PeopleFixtures::patient('Helper');
        PeopleFixtures::adult($group, $helperPerson, false);
        OwnMoveFixtures::start($holder, $child, '01812345678')->assertSessionHasNoErrors();
        $move = OwnMoveFixtures::pending($child);
        $care = AccountInvitation::factory()->caregiver()->create(['person_id' => $child->id, 'invited_by' => $holder->id]);

        PeopleFixtures::web($holder);
        PeopleFixtures::form('delete', "/app/people/{$sister->id}/own-account/{$move->id}")->assertNotFound();
        PeopleFixtures::form('delete', "/app/people/{$own->id}/own-account/{$move->id}")->assertNotFound();
        PeopleFixtures::form('delete', "/app/people/{$child->id}/own-account/{$care->id}")->assertNotFound();
        PeopleFixtures::web($helper);
        PeopleFixtures::form('delete', "/app/people/{$child->id}/own-account/{$move->id}")->assertNotFound();
        expect($move->refresh()->status)->toBe('pending')->and($care->refresh()->status)->toBe('pending');
    });
});

it('is counted among the invitations a locked account loses', function (): void {
    [$holder, , , $child] = OwnMoveFixtures::family();
    OwnMoveFixtures::start($holder, $child, FlowsFixtures::phone())->assertSessionHasNoErrors();
    $move = OwnMoveFixtures::pending($child);

    app(LockAccount::class)->handle(AccessFixtures::actor(['ADM']), $holder->id, 'Reported a stolen phone');

    expect($move->refresh()->status)->toBe('cancelled');
});
