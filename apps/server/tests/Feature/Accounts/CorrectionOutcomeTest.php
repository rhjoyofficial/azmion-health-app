<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Accounts\Actions\DataRights\ApplyCorrection;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decisions 29 and 32 after review RW8D1 (M4, M5, L1): a changed field always comes with words the patient
 * reads, the trail of the request names the changed fields and never a value, an erased person is written no more, and the
 * deletion of a removed dependant is announced too.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->ops = AccessFixtures::staff(['OPS'], 'Ops One');
});

function coutRequest(User $user, Person $person): DataRightsRequest
{
    return DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $user->id, 'type' => 'correction', 'details_enc' => 'My name is wrong']);
}

/** @param array<string, mixed> $data */
function coutPatch(DataRightsRequest $request, array $data): TestResponse
{
    RightsFixtures::panel(test()->ops, stepUp: true);

    return test()->patchJson("/admin/data-requests/{$request->id}", $data);
}

it('changes no field without words for the patient, at any step', function (): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    $request = coutRequest($user, $person);

    $answer = coutPatch($request, ['status' => 'in_progress', 'blood_group' => 'AB-', 'sex' => 'male', 'version' => PeopleFixtures::version($person)]);

    $answer->assertStatus(422)->assertJsonPath('code', 'outcome_required')->assertJsonStructure(['errors' => ['outcome']]);
    expect($person->refresh()->blood_group)->toBeNull()
        ->and($request->refresh()->status)->toBe('received')
        ->and(AccessFixtures::audits('person.updated'))->toBe([])
        ->and(AccessFixtures::audits('data_request.updated'))->toBe([]);
});

it('takes the step without words when the fields come back as they were', function (): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    $request = coutRequest($user, $person);

    coutPatch($request, ['status' => 'in_progress', 'name' => 'Rahima Begum', 'version' => PeopleFixtures::version($person)])->assertStatus(303);

    expect($request->refresh()->status)->toBe('in_progress');
});

it('names the changed fields on the history of the request, never a value', function (): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    $request = coutRequest($user, $person);

    coutPatch($request, ['status' => 'in_progress', 'name' => 'Rahima Khatun', 'blood_group' => 'AB-', 'sex' => $person->sex, 'outcome' => 'We changed the name and the blood group', 'version' => PeopleFixtures::version($person)])->assertStatus(303);

    $history = PeopleFixtures::page("/admin/data-requests/{$request->id}/history")[1]['history']['data'];
    $changes = array_column($history[0]['changes'], null, 'field');
    expect($person->refresh()->blood_group)->toBe('AB-')
        ->and($request->refresh()->outcome_enc)->toBe('We changed the name and the blood group')
        ->and($history)->toHaveCount(1)
        ->and($changes['corrected_fields']['kind'])->toBe('clear')
        ->and($changes['corrected_fields']['after'])->toBe('blood_group, display_name')
        ->and(json_encode($history))->not->toContain('Khatun')->not->toContain('AB-')
        ->and(RightsFixtures::auditText('data_request.updated'))->not->toContain('Khatun')->not->toContain('AB-');
});

it('names no field when none was changed', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = coutRequest($user, $person);

    coutPatch($request, ['status' => 'in_progress'])->assertStatus(303);

    expect(json_decode((string) AccessFixtures::audits('data_request.updated')[0]->after, true))->toBe(['status' => 'in_progress']);
});

it('writes nothing on an erased person', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = coutRequest($user, $person);
    DB::table('persons')->where('id', $person->id)->update(['erased_at' => $this->clock->now()->format('Y-m-d H:i:s.uP')]);
    $version = PeopleFixtures::version($person);

    $code = AccessFixtures::problem(fn () => DB::transaction(fn () => app(ApplyCorrection::class)->handle($user, $request, ['display_name' => 'Back Again'], $version)));

    expect($code)->toBe('field_not_allowed')->and($person->refresh()->display_name)->not->toBe('Back Again');
});

/* A deletion never starts unannounced, also for somebody the family removed. */

/** A deletion opened by operations for a child removed 31 days ago. @return array{0: User, 1: User, 2: FamilyGroup, 3: Person, 4: DataRightsRequest} */
function coutRemovedDeletion(Closure $before): array
{
    [$father, , $group, $child] = RightsFixtures::family();
    [$aunt, $own] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult($group, $own);
    DB::table('users')->whereIn('id', [$father->id, $aunt->id])->update(['locale' => 'en']);
    RightsFixtures::remove($father, $group, $child);
    $before($father, $aunt, $group);
    test()->clock->advance('31 days');
    RightsFixtures::panel(test()->ops, stepUp: true);
    PeopleFixtures::form('post', '/admin/data-requests', ['person_id' => $child->id, 'type' => 'deletion', 'reason' => 'The father wrote to us on paper'], '/admin/data-requests')->assertSessionHasNoErrors();

    return [$father->refresh(), $aunt->refresh(), $group, $child, DataRightsRequest::query()->where('person_id', $child->id)->sole()];
}

it('announces the deletion of a removed dependant to the managers they were removed from, with words that are true for them', function (): void {
    [$father, $aunt, , $child, $request] = coutRemovedDeletion(static fn () => null);

    coutPatch($request, ['status' => 'in_progress'])->assertStatus(303);

    foreach ([$father, $aunt] as $manager) {
        $notice = Notification::query()->where('user_id', $manager->id)->where('template_key', 'accounts.removed_deletion_in_progress')->sole();
        $texts = AccessFixtures::texts((string) $manager->phone_enc, 'accounts.removed_deletion_in_progress');
        expect($notice->body_enc)->toBe('We are looking at a request to delete the record of a removed family member. To keep it, contact us.')
            ->and($notice->person_id)->toBe($child->id)
            ->and($texts)->toHaveCount(1)
            ->and($texts[0])->toContain('To keep it, contact us.')->not->toContain('Tuni')->not->toContain('{{');
    }
    expect(Notification::query()->where('template_key', 'accounts.deletion_in_progress')->count())->toBe(0)
        ->and(AccessFixtures::notices($this->ops, 'accounts.removed_deletion_untold'))->toBe(0);
});

it('leaves out a manager who left that family or whose login is not open', function (): void {
    [$father, $aunt, , , $request] = coutRemovedDeletion(static fn (User $father, User $aunt) => $aunt->forceFill(['status' => 'closed', 'closed_at' => CarbonImmutable::now()])->save());

    coutPatch($request, ['status' => 'in_progress'])->assertStatus(303);

    expect(AccessFixtures::notices($father, 'accounts.removed_deletion_in_progress'))->toBe(1)
        ->and(AccessFixtures::notices($aunt, 'accounts.removed_deletion_in_progress'))->toBe(0)
        ->and(AccessFixtures::texts((string) $aunt->phone_enc, 'accounts.removed_deletion_in_progress'))->toBe([]);
});

it('tells operations when nobody of the family is left to tell', function (): void {
    $second = AccessFixtures::staff(['OPS'], 'Ops Two');
    [$father, $aunt, , , $request] = coutRemovedDeletion(function (User $father, User $aunt, FamilyGroup $group): void {
        foreach ([$aunt, $father] as $user) {
            $member = FamilyMember::query()->where('family_group_id', $group->id)->whereNull('left_at')
                ->whereIn('person_id', Person::query()->select('id')->where('user_id', $user->id))->sole();
            PeopleFixtures::web($user);
            PeopleFixtures::form('delete', "/app/family/{$group->id}/members/{$member->id}", [], '/app/family')->assertStatus(303)->assertSessionHasNoErrors();
        }
    });

    coutPatch($request, ['status' => 'in_progress'])->assertStatus(303);

    expect(AccessFixtures::notices($father, 'accounts.removed_deletion_in_progress') + AccessFixtures::notices($aunt, 'accounts.removed_deletion_in_progress'))->toBe(0)
        ->and(AccessFixtures::notices($this->ops, 'accounts.removed_deletion_untold'))->toBe(1)
        ->and(AccessFixtures::notices($second, 'accounts.removed_deletion_untold'))->toBe(1);
});
