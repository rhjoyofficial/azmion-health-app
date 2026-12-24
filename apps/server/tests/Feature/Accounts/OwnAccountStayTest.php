<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\PeopleLists;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\Scope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\ConsentFixtures;
use Tests\Support\OwnMoveFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 38, the end of the own-account move (part F3): the young person chooses whether to stay in the family as
 * an adult, for the days an invitation is valid (lead, 23 Dec 2026), and then what to share back (decision 17, the page that
 * exists). Staying opens nothing to anybody by itself, and gives no right over the family's dependants.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->withoutVite(); // the page is new, so a build made before it does not have it: here its props are what counts
});

/** A family whose child has moved to the own account just now. @return array{0: User, 1: Person, 2: FamilyGroup, 3: Person, 4: User} */
function oayMoved(): array
{
    [$holder, $own, $group, $child] = OwnMoveFixtures::family();
    PeopleFixtures::dependant($group, 'Tuni');
    [$young] = OwnMoveFixtures::young();
    OwnMoveFixtures::accept($young, OwnMoveFixtures::started($holder, $child, $young))->assertStatus(303)->assertSessionHasNoErrors();

    return [$holder, $own, $group, $child->refresh(), $young->refresh()];
}

function oayStay(User $young, array $change = []): TestResponse
{
    PeopleFixtures::web($young);

    return PeopleFixtures::form('post', '/app/family/stay', array_replace(['ticks' => ['family_membership' => true], 'versions' => ['family_membership' => 1]], $change), '/app/family/stay');
}

it('asks the young person, with the text about a family and the last day', function (): void {
    [, , $group, , $young] = oayMoved();
    PeopleFixtures::web($young);

    [$component, $props] = PeopleFixtures::page('/app/family/stay');

    $until = PeopleLists::iso(CarbonImmutable::now()->addDays(7));
    expect($component)->toBe('patient/account/own-account-stay')
        ->and(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['familyName'])->toBe($group->name)
        ->and($props['until'])->toBe($until)
        ->and(array_column($props['documents'], 'key'))->toBe(['family_membership'])
        ->and($props['actions'])->toBe(['stay' => '/app/family/stay', 'back' => '/app/family'])
        // Who leaves it for later finds it with the invitations.
        ->and(PeopleFixtures::page('/app/invitations')[1]['stay'])->toBe(['familyName' => $group->name, 'until' => $until, 'url' => '/app/family/stay']);
});

it('asks them also when the move did not fall on a full second, as it never does outside a test', function (): void {
    $this->clock->set($this->clock->now()->addMicroseconds(854596));
    [, , $group, $child, $young] = oayMoved();
    PeopleFixtures::web($young);

    expect(PeopleFixtures::page('/app/invitations')[1]['stay']['familyName'] ?? null)->toBe($group->name);
    PeopleFixtures::visit('/app/family/stay')->assertOk();
    oayStay($young)->assertStatus(303)->assertSessionHasNoErrors()->assertRedirect("/app/people/{$child->id}/sharing");
});

it('lets them stay as an adult without a right over the dependants, with their own consent, and leads to what they share', function (): void {
    [$holder, , $group, $child, $young] = oayMoved();
    $sister = Person::query()->where('display_name', 'Tuni')->sole();
    $this->clock->advance('1 day');

    oayStay($young)->assertStatus(303)->assertSessionHasNoErrors()->assertRedirect("/app/people/{$child->id}/sharing");

    $rows = FamilyMember::query()->where('person_id', $child->id)->orderByRaw("(member_role = 'adult')")->get();
    expect($rows)->toHaveCount(2)
        ->and([$rows[1]->family_group_id, $rows[1]->member_role, $rows[1]->relationship, $rows[1]->can_manage_dependants, $rows[1]->left_at])->toBe([$group->id, 'adult', 'son', false, null])
        ->and([ConsentFixtures::last($child->id)->key, ConsentFixtures::last($child->id)->given_by_user_id, ConsentFixtures::last($child->id)->context])->toBe(['family_membership', $young->id, 'family'])
        ->and(AccessFixtures::notices($holder, 'accounts.invitation_accepted'))->toBe(1)
        ->and(DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_id', $young->id)->where('code', 'FAD')->whereNull('revoked_at')->exists())->toBeTrue()
        // Nothing opens in either direction.
        ->and(AccessGrant::query()->where('person_id', $child->id)->whereNull('revoked_at')->count())->toBe(0)
        ->and(app(PersonAccess::class)->anyBasis($holder, $child->id))->toBeNull()
        ->and(app(PersonAccess::class)->basis($young, $sister->id, Scope::Profile))->toBeNull();
    PeopleFixtures::web($young->refresh());
    PeopleFixtures::visit("/app/people/{$child->id}/sharing")->assertOk();
    // Once is enough.
    PeopleFixtures::visit('/app/family/stay')->assertNotFound();
    expect(PeopleFixtures::page('/app/invitations')[1]['stay'])->toBeNull();
});

it('needs the tick and the version that was shown', function (array $change): void {
    [, , , $child, $young] = oayMoved();

    expect(PeopleFixtures::errors(oayStay($young, $change)))->not->toBe([])
        ->and(FamilyMember::query()->where('person_id', $child->id)->whereNull('left_at')->count())->toBe(0);
})->with(['no tick' => [['ticks' => []]], 'an old version' => [['versions' => ['family_membership' => 0]]]]);

it('writes the consent on the words that were read, and none without their language', function (): void {
    [, , , $child, $young] = oayMoved();

    expect(array_keys(PeopleFixtures::errors(oayStay($young, ['shownLocale' => null]))))->toBe(['shownLocale'])
        ->and(FamilyMember::query()->where('person_id', $child->id)->whereNull('left_at')->count())->toBe(0);

    oayStay($young, ['shownLocale' => 'en'])->assertSessionHasNoErrors();

    $row = DB::table('consent_records as r')->join('consent_documents as d', 'd.id', '=', 'r.consent_document_id')->where('r.person_id', $child->id)->where('d.key', 'family_membership')->sole();
    expect([$row->locale, $row->action, $row->context, $row->given_by_user_id])->toBe(['en', 'given', 'family', $young->id]);
});

it('is open for the days of an invitation and not a second longer', function (): void {
    app(SettingsService::class)->asSystem()->set('accounts.invite_valid_days', 2, SettingScope::global(), 'Test');
    [, , , $child, $young] = oayMoved();
    $this->clock->advance('2 days');

    oayStay($young)->assertNotFound();
    PeopleFixtures::visit('/app/family/stay')->assertNotFound();

    expect(FamilyMember::query()->where('person_id', $child->id)->whereNull('left_at')->count())->toBe(0);
});

it('is no way back for an adult who left or was removed, nor for anybody who never moved', function (): void {
    [$holder, , , $child, $young] = oayMoved();
    oayStay($young)->assertSessionHasNoErrors();
    FamilyMember::query()->where('person_id', $child->id)->whereNull('left_at')->sole()->forceFill(['left_at' => now()])->save();

    oayStay($young->refresh())->assertNotFound();
    // A parent, and somebody without any family.
    oayStay($holder->refresh())->assertNotFound();
    oayStay(PeopleFixtures::patient('Stranger')[0])->assertNotFound();
});

it('takes a place in the family like every member', function (): void {
    [, , $group, $child, $young] = oayMoved();
    DB::table('family_groups')->where('id', $group->id)->update(['max_members_snapshot' => 2]);

    expect(implode(' ', PeopleFixtures::errors(oayStay($young))))->toBe(__('accounts_errors.family_full'))
        ->and(FamilyMember::query()->where('person_id', $child->id)->whereNull('left_at')->count())->toBe(0);
});
