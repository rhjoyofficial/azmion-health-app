<?php

declare(strict_types=1);

use App\Modules\Accounts\Actions\DataRights\TransitionDataRequest;
use App\Modules\Accounts\Http\Requests\Admin\WorkDataRequestRequest;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Support\LegalHolds;
use Carbon\CarbonImmutable;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decisions 32 and 34 (group D1) with CR-28 of 22 Dec: the steps staff may take stand in one table, so one
 * more status is one more row, and a legal hold can be placed at every point until the data is really gone.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
});

it('takes the statuses the form accepts from the one table of steps', function (): void {
    $table = (new ReflectionClassConstant(TransitionDataRequest::class, 'NEXT'))->getValue();
    $inTable = array_values(array_unique(array_merge(...array_map(fn (array $steps): array => array_merge([], ...array_values($steps)), array_values($table)))));

    expect(TransitionDataRequest::statuses())->toEqualCanonicalizing($inTable)
        ->and((new WorkDataRequestRequest)->rules()['status'])->toContain('in:'.implode(',', TransitionDataRequest::statuses()));
});

it('has no hand-made way from any status of a deletion to done', function (): void {
    foreach (['received', 'in_progress', 'waiting_patient', 'done', 'refused', 'cancelled'] as $status) {
        $request = (new DataRightsRequest)->forceFill(['type' => 'deletion', 'status' => $status]);

        expect(TransitionDataRequest::next($request))->not->toContain('done');
    }
});

it('places a legal hold whatever the deletion request says and with the login switched off, until the person is erased', function (string $status): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $user->id, 'type' => 'deletion']);
    foreach (['received' => [], 'in_progress' => ['in_progress'], 'waiting_patient' => ['in_progress', 'waiting_patient'], 'refused' => ['in_progress', 'refused']][$status] as $step) {
        $request->forceFill(['status' => $step])->save();
    }
    $user->forceFill(['status' => 'closed', 'closed_at' => CarbonImmutable::now()])->save();
    RightsFixtures::panel(AccessFixtures::staff(['ADM'], 'Admin One'), stepUp: true);

    PeopleFixtures::form('post', '/admin/legal-holds', ['person_id' => $person->id, 'reason' => 'Court order 12 of 2027, police station Barguna'], '/admin/legal-holds')
        ->assertRedirect('/admin/legal-holds')->assertSessionHasNoErrors();

    expect(app(LegalHolds::class)->blocks($person->id))->toBeTrue();
})->with(['received', 'in_progress', 'waiting_patient', 'refused']);
