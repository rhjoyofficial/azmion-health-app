<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Support\AuthProblem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 16: the holder hands the family to another active adult. In one transaction the old holder row
 * becomes `adult`, the new one `holder`, then the group points at it. It hands over who may invite and remove, so it needs
 * a fresh step-up and waits out the cool-off (decision 46).
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** @return array{0: FamilyGroup, 1: User, 2: Person, 3: User, 4: FamilyMember} */
function htrFamily(bool $manages = true): array
{
    [$holder, $karim] = PeopleFixtures::patient('Karim Ali');
    [$adult, $salma] = PeopleFixtures::patient('Salma');
    $group = PeopleFixtures::group($karim);
    $member = PeopleFixtures::adult($group, $salma, $manages);

    return [$group, $holder, $karim, $adult, $member];
}

function htrRow(FamilyGroup $group, Person $person): FamilyMember
{
    return FamilyMember::query()->where('family_group_id', $group->id)->where('person_id', $person->id)->sole();
}

it('hands the family over: both rows swap, the group follows, the new holder is told', function (bool $managed): void {
    [$group, $holder, $karim, $adult, $member] = htrFamily($managed);
    PeopleFixtures::web($holder, stepUp: true);

    PeopleFixtures::form('post', "/app/family/{$group->id}/holder", ['member_id' => $member->id], '/app/family')
        ->assertStatus(303)->assertRedirect('/app/family')->assertSessionHasNoErrors();

    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    expect($group->refresh()->only(['holder_member_id', 'holder_user_id']))->toBe(['holder_member_id' => $member->id, 'holder_user_id' => $adult->id])
        ->and($member->refresh()->only(['member_role', 'can_manage_dependants', 'left_at']))->toBe(['member_role' => 'holder', 'can_manage_dependants' => true, 'left_at' => null])
        ->and(htrRow($group, $karim)->only(['member_role', 'can_manage_dependants', 'left_at']))->toBe(['member_role' => 'adult', 'can_manage_dependants' => true, 'left_at' => null])
        ->and(AccessFixtures::audits('family_group.holder_transferred'))->toHaveCount(1);
    $notice = PeopleFixtures::notice('accounts.holder_transferred');
    expect($notice->user_id)->toBe($adult->id)->and($notice->body_enc)->toContain($group->name);
})->with(['who managed dependants' => [true], 'who did not' => [false]]);

it('tells the new holder, in their language, that the waiting invitations have ended and can be sent again', function (string $locale, string $words): void {
    [$group, $holder, , $adult, $member] = htrFamily();
    DB::table('users')->where('id', $adult->id)->update(['locale' => $locale]);
    PeopleFixtures::web($holder, stepUp: true);

    PeopleFixtures::form('post', "/app/family/{$group->id}/holder", ['member_id' => $member->id])->assertSessionHasNoErrors();

    $body = PeopleFixtures::notice('accounts.holder_transferred')->body_enc;
    expect($body)->toContain($group->name)->and($body)->toEndWith($words);
})->with([
    'bn' => ['bn', 'বড়দের যে আমন্ত্রণগুলো অপেক্ষায় ছিল, সেগুলো শেষ হয়ে গেছে। আপনি চাইলে আবার পাঠাতে পারবেন।'],
    'en' => ['en', 'Invitations to adults that were still waiting have ended. You can send them again.'],
]);

it('moves the holder rights with it: the old holder may leave, the new one invites', function (): void {
    [$group, $holder, $karim, $adult, $member] = htrFamily();
    PeopleFixtures::web($holder, stepUp: true);
    PeopleFixtures::form('post', "/app/family/{$group->id}/holder", ['member_id' => $member->id])->assertSessionHasNoErrors();

    PeopleFixtures::form('post', "/app/family/{$group->id}/invitations", ['phone' => '01711000321', 'confirmed' => true, 'relationship' => 'spouse'])->assertStatus(303)->assertSessionHasErrors('form');
    PeopleFixtures::form('post', "/app/family/{$group->id}/holder", ['member_id' => $member->id])->assertStatus(303)->assertSessionHasErrors('form');
    PeopleFixtures::form('delete', "/app/family/{$group->id}/members/".htrRow($group, $karim)->id)->assertStatus(303)->assertSessionHasNoErrors();
    PeopleFixtures::web($adult, stepUp: true);
    PeopleFixtures::form('post', "/app/family/{$group->id}/invitations", ['phone' => '01711000321', 'confirmed' => true, 'relationship' => 'spouse'])->assertStatus(303)->assertSessionHasNoErrors();

    expect(htrRow($group, $karim)->left_at)->not->toBeNull()->and(DB::table('account_invitations')->where('family_group_id', $group->id)->count())->toBe(1);
});

it('needs a fresh step-up and no cool-off', function (): void {
    [$group, $holder, , , $member] = htrFamily();
    $url = "/app/family/{$group->id}/holder";
    PeopleFixtures::web($holder);
    PeopleFixtures::form('post', $url, ['member_id' => $member->id])->assertSessionHas(AuthProblem::FLASH.'.code', 'step_up_required');

    $holder->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHour()])->save();
    PeopleFixtures::web($holder, stepUp: true);
    PeopleFixtures::form('post', $url, ['member_id' => $member->id])->assertSessionHas(AuthProblem::FLASH.'.code', 'cooloff_active');

    expect($group->refresh()->holder_user_id)->toBe($holder->id);
});

it('takes only a live adult of this group', function (string $target): void {
    [$group, $holder, $karim, , $member] = htrFamily();
    [, $other] = PeopleFixtures::patient('Other');
    $id = match ($target) {
        'a dependant' => FamilyMember::query()->where('person_id', PeopleFixtures::dependant($group)->id)->sole()->id,
        'an adult who left' => tap($member, fn (FamilyMember $row) => $row->forceFill(['left_at' => CarbonImmutable::now()])->save())->id,
        'a member of another family' => htrRow(PeopleFixtures::group($other), $other)->id,
        'themself' => htrRow($group, $karim)->id,
        'nobody' => (string) Str::uuid7(),
    };
    PeopleFixtures::web($holder, stepUp: true);

    PeopleFixtures::form('post', "/app/family/{$group->id}/holder", ['member_id' => $id])->assertStatus(303)->assertSessionHasErrors('form');

    expect($group->refresh()->holder_user_id)->toBe($holder->id);
})->with(['a dependant', 'an adult who left', 'a member of another family', 'themself', 'nobody']);

it('refuses a member id that is no id as a form fault', function (): void {
    [$group, $holder] = htrFamily();
    PeopleFixtures::web($holder, stepUp: true);

    expect(array_keys(PeopleFixtures::errors(PeopleFixtures::form('post', "/app/family/{$group->id}/holder", ['member_id' => 'x']))))->toBe(['member_id']);
});

it('lets no adult take the family for themself', function (): void {
    [$group, $holder, , $adult, $member] = htrFamily();
    PeopleFixtures::web($adult, stepUp: true);

    PeopleFixtures::form('post', "/app/family/{$group->id}/holder", ['member_id' => $member->id])->assertStatus(303)->assertSessionHasErrors('form');

    expect($group->refresh()->holder_user_id)->toBe($holder->id);
});

it('refuses an adult who already holds a family of their own', function (): void {
    [$group, $holder, , $adult, $member] = htrFamily();
    PeopleFixtures::group(Person::query()->findOrFail($member->person_id));
    PeopleFixtures::web($holder, stepUp: true);

    $answer = PeopleFixtures::form('post', "/app/family/{$group->id}/holder", ['member_id' => $member->id]);

    expect(PeopleFixtures::errors($answer))->toBe(['form' => __('accounts_errors.member_holds_family')])
        ->and($group->refresh()->holder_user_id)->toBe($holder->id)->and($adult->id)->not->toBe($holder->id);
});

it('hands over from the app', function (): void {
    [$group, $holder, , $adult, $member] = htrFamily();
    $url = "/api/v1/families/{$group->id}/holder";

    PeopleFixtures::api('POST', $url, ['member_id' => $member->id], PeopleFixtures::app($holder))->assertForbidden()->assertJsonPath('code', 'step_up_required');
    PeopleFixtures::api('POST', $url, ['member_id' => $member->id], PeopleFixtures::app($holder, stepUp: true))->assertOk()->assertJsonPath('id', $group->id);

    expect($group->refresh()->holder_user_id)->toBe($adult->id);
});
