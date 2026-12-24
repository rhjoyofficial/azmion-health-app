<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\Scope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ActingFor;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 49 (R26): a removed dependant can be brought back by an active manager of the same group for
 * accounts.dependant_restore_days. Until then only `removed_record` is left on them; after it, nothing.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** A dependant removed through the page. @return array{0: User, 1: FamilyGroup, 2: Person} */
function remRemoved(): array
{
    [$user, $holder] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($holder, max: 3);
    $child = PeopleFixtures::dependant($group);
    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::form('delete', "/app/family/{$group->id}/dependants/{$child->id}")->assertStatus(303)->assertSessionHasNoErrors();

    return [$user, $group, $child->refresh()];
}

function remUrl(FamilyGroup $group, Person $child): string
{
    return "/app/family/{$group->id}/dependants/{$child->id}/restore";
}

function remHasFad(User $user): bool
{
    return DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
        ->where('user_roles.user_id', $user->id)->whereNull('user_roles.revoked_at')->where('roles.code', 'FAD')->exists();
}

it('brings a dependant back on the same member row, tells the other managers, audits, and gives the role back', function (): void {
    [$user, $group, $child] = remRemoved();
    [$other, $adult] = PeopleFixtures::patient('Salma');
    PeopleFixtures::adult($group, $adult);
    $rowId = FamilyMember::query()->where('person_id', $child->id)->value('id');
    PeopleFixtures::web($user);

    PeopleFixtures::form('post', remUrl($group, $child), [], '/app/family')->assertStatus(303)->assertRedirect('/app/family')->assertSessionHasNoErrors();

    $row = FamilyMember::query()->where('person_id', $child->id)->sole();
    expect($row->id)->toBe($rowId)
        ->and($row->left_at)->toBeNull()
        ->and($child->refresh()->deleted_at)->toBeNull()
        ->and(remHasFad($user))->toBeTrue()
        ->and(DB::table('notifications')->where('template_key', 'accounts.dependant_restored')->pluck('user_id')->all())->toBe([$other->id]);
    ActingFor::assertAuditedActingFor($child->id, 'dependant.restored');
    PeopleFixtures::visit("/app/people/{$child->id}")->assertOk();
});

it('restores without a step-up, also when the holder was alone after the removal (the role is not needed to undo it)', function (): void {
    [$user, $group, $child] = remRemoved();
    expect(remHasFad($user))->toBeFalse();
    PeopleFixtures::web($user);

    [, $props] = PeopleFixtures::page('/app/family');
    expect($props['groups'][0]['removed'][0]['restoreUrl'])->toBe(remUrl($group, $child));
    PeopleFixtures::form('post', remUrl($group, $child))->assertSessionHasNoErrors();

    expect($child->refresh()->deleted_at)->toBeNull();
});

it('ends with the window: the last day works, the moment after answers 404', function (string $wait, bool $open): void {
    app(SettingsService::class)->asSystem()->set('accounts.dependant_restore_days', 10, SettingScope::global(), 'Test');
    [$user, $group, $child] = remRemoved();
    $this->clock->advance($wait);
    PeopleFixtures::web($user);

    [, $props] = PeopleFixtures::page('/app/family');
    expect($props['groups'][0]['removed'])->toHaveCount($open ? 1 : 0);
    $answer = PeopleFixtures::form('post', remUrl($group, $child))->assertStatus(303);
    expect(array_keys(PeopleFixtures::errors($answer)))->toBe($open ? [] : ['form']);
    expect($child->refresh()->deleted_at === null)->toBe($open);
})->with([['239 hours', true], ['240 hours', false]]);

it('answers family_full when the place was taken meanwhile, and changes nothing', function (): void {
    [$user, $group, $child] = remRemoved();
    PeopleFixtures::dependant($group, 'Rafi');
    PeopleFixtures::dependant($group, 'Mina');
    PeopleFixtures::web($user);

    $answer = PeopleFixtures::form('post', remUrl($group, $child));

    expect(PeopleFixtures::errors($answer))->toBe(['form' => __('accounts_errors.family_full')])
        ->and($child->refresh()->deleted_at)->not->toBeNull()
        ->and(FamilyMember::query()->where('person_id', $child->id)->value('left_at'))->not->toBeNull();
});

it('leaves a manager inside the window exactly the removed record, and everyone else nothing', function (): void {
    [$user, $group, $child] = remRemoved();
    [$adultUser, $adult] = PeopleFixtures::patient('Salma');
    PeopleFixtures::adult($group, $adult, manages: false);
    [$leftUser, $left] = PeopleFixtures::patient('Left');
    PeopleFixtures::adult($group, $left)->forceFill(['left_at' => CarbonImmutable::now()])->save();
    app()->forgetScopedInstances();
    $access = app(PersonAccess::class);

    foreach (Scope::cases() as $scope) {
        expect($access->allows($user, $child->id, $scope)?->value)->toBe($scope === Scope::RemovedRecord ? 'family_manager' : null)
            ->and($access->allows($adultUser, $child->id, $scope))->toBeNull()
            ->and($access->allows($leftUser, $child->id, $scope))->toBeNull();
    }
});

it('is closed to an adult without the right, a stranger, a former manager and the wrong group', function (string $who): void {
    [$holderUser, $group, $child] = remRemoved();
    [$user, $person] = PeopleFixtures::patient('Salma');
    $own = PeopleFixtures::group($person);
    PeopleFixtures::dependant($own, 'Own child');
    if ($who !== 'stranger' && $who !== 'wrong group') {
        $row = PeopleFixtures::adult($group, $person, manages: $who === 'former');
        if ($who === 'former') {
            $row->forceFill(['left_at' => CarbonImmutable::now()])->save();
        }
    }
    [$actor, $url] = $who === 'wrong group' ? [$holderUser, remUrl($own, $child)] : [$user, remUrl($group, $child)];
    PeopleFixtures::web($actor);

    PeopleFixtures::form('post', $url)->assertStatus(303)->assertSessionHasErrors('form');
    expect($child->refresh()->deleted_at)->not->toBeNull();
})->with(['stranger', 'adult', 'former', 'wrong group']);

it('answers 404 for a dependant who was never removed', function (): void {
    [$user, $holder] = PeopleFixtures::patient();
    $group = PeopleFixtures::group($holder);
    $child = PeopleFixtures::dependant($group);
    PeopleFixtures::web($user);

    PeopleFixtures::form('post', remUrl($group, $child))->assertStatus(303)->assertSessionHasErrors('form');
    expect(AccessFixtures::audits('dependant.restored'))->toBe([]);
});

it('restores from the app (POST /profiles/{id}/restore)', function (): void {
    [$user, , $child] = remRemoved();

    PeopleFixtures::api('POST', "/api/v1/profiles/{$child->id}/restore", [], PeopleFixtures::app($user))->assertOk()->assertJsonPath('id', $child->id);
    expect($child->refresh()->deleted_at)->toBeNull();
    PeopleFixtures::api('POST', "/api/v1/profiles/{$child->id}/restore", [], PeopleFixtures::app($user))->assertNotFound();
});
