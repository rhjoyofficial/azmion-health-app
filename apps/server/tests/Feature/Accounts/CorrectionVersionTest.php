<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\DataRightsRequest;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decision 32 (group D1): the right form of the stale-version case of CorrectionTest, which changes the profile
 * through an address the website does not have. Here the family saves first (PUT /app/people/{person}/profile).
 */

it('refuses a correction typed on an older version, and changes neither the person nor the request', function (): void {
    AccessFixtures::boot();
    $ops = AccessFixtures::staff(['OPS'], 'Ops One');
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    $request = DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $user->id, 'type' => 'correction', 'details_enc' => 'It is wrong']);
    $request->forceFill(['status' => 'in_progress'])->save();
    $old = PeopleFixtures::version($person);
    PeopleFixtures::web($user);
    PeopleFixtures::form('put', "/app/people/{$person->id}/profile", ['name' => 'Rahima Khatun', 'version' => $old], '/app/account')->assertStatus(303)->assertSessionHasNoErrors();
    expect($person->refresh()->display_name)->toBe('Rahima Khatun');
    RightsFixtures::panel($ops);
    $send = ['status' => 'done', 'outcome' => 'We corrected it', 'name' => 'Rahima Akter', 'birth_date' => '1990-04-12', 'sex' => 'female', 'preferred_language' => 'bn', 'blood_group' => null];

    test()->patchJson("/admin/data-requests/{$request->id}", [...$send, 'version' => $old])->assertStatus(409)->assertJsonPath('code', 'stale_write');

    expect($person->refresh()->display_name)->toBe('Rahima Khatun')
        ->and($request->refresh()->status)->toBe('in_progress')
        ->and($request->outcome_enc)->toBeNull();

    test()->patchJson("/admin/data-requests/{$request->id}", [...$send, 'version' => PeopleFixtures::version($person)])->assertStatus(303);

    expect($person->refresh()->display_name)->toBe('Rahima Akter')->and($request->refresh()->status)->toBe('done');
});
