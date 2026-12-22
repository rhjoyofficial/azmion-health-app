<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Policies\LegalHoldPolicy;
use App\Modules\Accounts\Support\LegalHolds;
use App\Modules\Calls\Models\Consult;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\PermissionSet;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\AdminGrants;
use Tests\Support\AdminPagesContract;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decision 34 (group D1): an admin places and releases a legal hold on the admin panel, with a fresh step-up
 * and a written reason. A release is one admin's word and never quiet: every active admin is told, the releaser too.
 * LegalHoldTest holds the reader LegalHolds::blocks(); the callers have their cases with their own groups.
 */

const LHA_REASON = 'Court order 12 of 2027, police station Barguna';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::staff(['ADM'], 'Admin One');
});

/** @param array<string, mixed> $data */
function lhaPlace(array $data): TestResponse
{
    return PeopleFixtures::form('post', '/admin/legal-holds', $data, '/admin/legal-holds');
}

it('places a hold on a person and on a consult, with the reason in the audit row', function (string $on): void {
    [, $person] = PeopleFixtures::patient();
    $consult = Consult::factory()->create();
    $subject = $on === 'person' ? $person->id : $consult->id;
    RightsFixtures::panel($this->admin, stepUp: true);

    lhaPlace(["{$on}_id" => $subject, 'reason' => '  '.LHA_REASON.' '])->assertRedirect('/admin/legal-holds')->assertSessionHasNoErrors();

    $hold = LegalHold::query()->sole();
    $audit = AccessFixtures::audits('legal_hold.placed');
    expect($hold->getAttribute("{$on}_id"))->toBe($subject)
        ->and($hold->reason)->toBe(LHA_REASON)
        ->and($hold->placed_by)->toBe($this->admin->id)
        ->and($hold->placed_at->equalTo($this->clock->now()))->toBeTrue()
        ->and(app(LegalHolds::class)->blocks($on === 'person' ? $person->id : (string) $consult->person_id))->toBeTrue()
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->reason)->toBe(LHA_REASON)
        ->and($audit[0]->subject_id)->toBe($hold->id);
})->with(['person', 'consult']);

it('refuses a hold that names nobody, both, an erased person, or no real reason', function (string $case, string $field): void {
    [, $person] = PeopleFixtures::patient();
    $nobody = '01900000-0000-7000-8000-000000000001';
    if ($case === 'erased') {
        DB::table('persons')->where('id', $person->id)->update(['erased_at' => $this->clock->now()->format('Y-m-d H:i:s.uP')]);
    }
    RightsFixtures::panel($this->admin, stepUp: true);

    lhaPlace(match ($case) {
        'unknown person' => ['person_id' => $nobody, 'reason' => LHA_REASON],
        'unknown consult' => ['consult_id' => $nobody, 'reason' => LHA_REASON],
        'both' => ['person_id' => $person->id, 'consult_id' => $nobody, 'reason' => LHA_REASON],
        'none' => ['reason' => LHA_REASON],
        'erased' => ['person_id' => $person->id, 'reason' => LHA_REASON],
        'short reason' => ['person_id' => $person->id, 'reason' => 'nineteen characters   '],
    })->assertSessionHasErrors($field);

    expect(LegalHold::query()->count())->toBe(0)->and(AccessFixtures::audits('legal_hold.placed'))->toHaveCount(0);
})->with([
    ['unknown person', 'person_id'], ['unknown consult', 'consult_id'], ['both', 'person_id'], ['none', 'person_id'], ['erased', 'person_id'], ['short reason', 'reason'],
]);

it('asks for a fresh step-up on both writes', function (): void {
    [, $person] = PeopleFixtures::patient();
    $hold = LegalHold::factory()->create(['person_id' => $person->id, 'placed_by' => $this->admin->id]);
    RightsFixtures::panel($this->admin);

    lhaPlace(['person_id' => $person->id, 'reason' => LHA_REASON])->assertSessionHas(AuthProblem::FLASH.'.code', 'step_up_required');
    test()->deleteJson("/admin/legal-holds/{$hold->id}", ['reason' => 'It ended'])->assertForbidden()->assertJsonPath('code', 'step_up_required');

    expect(LegalHold::query()->count())->toBe(1)->and($hold->refresh()->released_at)->toBeNull();
});

it('releases a hold once and tells every active admin, the releaser too', function (): void {
    [, $person] = PeopleFixtures::patient('Rahima Begum');
    $second = AccessFixtures::staff(['ADM'], 'Admin Two');
    $locked = AccessFixtures::staff(['ADM'], 'Admin Three');
    $locked->forceFill(['status' => 'locked'])->save();
    $ops = AccessFixtures::staff(['OPS'], 'Ops One');
    $hold = LegalHold::factory()->create(['person_id' => $person->id, 'placed_by' => $second->id]);
    RightsFixtures::panel($this->admin, stepUp: true);

    PeopleFixtures::form('delete', "/admin/legal-holds/{$hold->id}", ['reason' => 'The court lifted the order'], '/admin/legal-holds')
        ->assertRedirect('/admin/legal-holds')->assertSessionHasNoErrors();
    test()->deleteJson("/admin/legal-holds/{$hold->id}", ['reason' => 'Again'])->assertStatus(409)->assertJsonPath('code', 'hold_released');

    $hold->refresh();
    $audit = AccessFixtures::audits('legal_hold.released');
    $body = Notification::query()->where('template_key', 'accounts.legal_hold_released')->where('user_id', $second->id)->sole()->body_enc;
    expect($hold->released_by)->toBe($this->admin->id)
        ->and($hold->release_reason)->toBe('The court lifted the order')
        ->and(app(LegalHolds::class)->blocks($person->id))->toBeFalse()
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->reason)->toBe('The court lifted the order')
        ->and(AccessFixtures::notices($this->admin, 'accounts.legal_hold_released'))->toBe(1)
        ->and(AccessFixtures::notices($second, 'accounts.legal_hold_released'))->toBe(1)
        ->and(AccessFixtures::notices($locked, 'accounts.legal_hold_released'))->toBe(0)
        ->and(AccessFixtures::notices($ops, 'accounts.legal_hold_released'))->toBe(0)
        // Who, when (Dhaka time), why and which hold; nothing of the patient.
        ->and($body)->toContain('Admin One')
        ->and($body)->toContain('15/01/2027 12:00')
        ->and($body)->toContain('The court lifted the order')
        ->and($body)->toContain($hold->id)
        ->and($body)->not->toContain('Rahima');
});

it('needs a reason to release, and answers 404 for an unknown hold', function (): void {
    $hold = LegalHold::factory()->create(['placed_by' => $this->admin->id]);
    RightsFixtures::panel($this->admin, stepUp: true);

    PeopleFixtures::form('delete', "/admin/legal-holds/{$hold->id}", ['reason' => '  '], '/admin/legal-holds')->assertSessionHasErrors('reason');
    test()->deleteJson('/admin/legal-holds/01900000-0000-7000-8000-000000000001', ['reason' => 'It ended'])->assertNotFound();
    test()->deleteJson('/admin/legal-holds/not-an-id', ['reason' => 'It ended'])->assertNotFound();

    expect($hold->refresh()->released_at)->toBeNull();
});

it('lists the live holds first, as the page contract says', function (): void {
    [, $person] = PeopleFixtures::patient('Rahima Begum');
    $consult = Consult::factory()->create();
    $live = LegalHold::factory()->create(['person_id' => $person->id, 'placed_by' => $this->admin->id]);
    $done = LegalHold::factory()->create(['person_id' => $person->id, 'placed_by' => $this->admin->id]);
    $done->forceFill(['released_by' => $this->admin->id, 'released_at' => $this->clock->now(), 'release_reason' => 'The case is closed'])->save();
    $onConsult = LegalHold::factory()->onConsult($consult->id)->create(['placed_by' => $this->admin->id]);
    RightsFixtures::panel($this->admin);

    [$component, $props] = PeopleFixtures::page('/admin/legal-holds');

    $rows = array_column($props['holds']['data'], null, 'holdId');
    expect($component)->toBe('admin/legal-holds')
        ->and(AdminPagesContract::mismatches($component, $props))->toBe([])
        ->and(array_column($props['holds']['data'], 'holdId'))->toHaveCount(3)
        ->and($props['holds']['data'][2]['holdId'])->toBe($done->id)
        ->and($rows[$live->id]['subject'])->toBe(['type' => 'person', 'id' => $person->id, 'label' => 'Rahima Begum'])
        ->and($rows[$onConsult->id]['subject']['type'])->toBe('consult')
        ->and($rows[$onConsult->id]['subject']['label'])->toBe((string) DB::table('persons')->where('id', $consult->person_id)->value('display_name'))
        ->and($rows[$live->id]['placedByName'])->toBe('Admin One')
        ->and($rows[$live->id]['releaseUrl'])->toEndWith("/admin/legal-holds/{$live->id}")
        ->and($rows[$done->id]['releaseUrl'])->toBeNull()
        ->and($rows[$done->id]['releasedByName'])->toBe('Admin One');
});

it('is for admins alone: no other role, not even with the key, no patient, no guest, no API', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $hold = LegalHold::factory()->create(['person_id' => $person->id, 'placed_by' => $this->admin->id]);
    $ops = AccessFixtures::staff(['OPS'], 'Ops One');

    test()->getJson('/admin/legal-holds')->assertUnauthorized();
    PeopleFixtures::web($user, stepUp: true);
    test()->getJson('/admin/legal-holds')->assertForbidden()->assertJsonPath('code', 'wrong_surface');
    PeopleFixtures::api('get', '/api/v1/admin/legal-holds', [], PeopleFixtures::app($user, stepUp: true))->assertNotFound();
    RightsFixtures::panel($ops, stepUp: true);
    PeopleFixtures::visit('/admin/legal-holds')->assertForbidden();

    AdminGrants::unguarded(fn () => DB::statement("INSERT INTO role_permissions (role_id, permission_id)
        SELECT r.id, p.id FROM roles r, permissions p WHERE r.code = 'OPS' AND p.key = 'foundation.legal_holds.manage'"));
    app(PermissionSet::class)->flush();
    RightsFixtures::panel($ops, stepUp: true);

    expect($ops->can('foundation.legal_holds.manage'))->toBeTrue()
        ->and(app(LegalHoldPolicy::class)->viewAny($ops))->toBeFalse();
    PeopleFixtures::visit('/admin/legal-holds')->assertForbidden();
    test()->postJson('/admin/legal-holds', ['person_id' => $person->id, 'reason' => LHA_REASON])->assertForbidden();
    test()->deleteJson("/admin/legal-holds/{$hold->id}", ['reason' => 'It ended'])->assertForbidden();
    expect(LegalHold::query()->count())->toBe(1)->and($hold->refresh()->released_at)->toBeNull();
});
