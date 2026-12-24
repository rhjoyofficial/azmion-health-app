<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\SettingsFixtures;

/*
 * The AD-08 staff routes (plan-WP-09 routes table, decisions 35 to 38 and 54). Every /admin/staff/{user}/... route binds
 * {user} to accounts of kind staff or partner only and answers 404 for a patient or a doctor id (decision 38). The list
 * opens for foundation.users.lock (ADM and OPS), shown to OPS without the invite and without the detail page; the detail
 * page and every write are ADM's. Lock, unlock, reset second step call the WP-07 Actions. The props follow
 * resources/js/types/admin-pages.d.ts (the pages are group F's).
 */

const ADMIN_STAFF_SHARED_PROPS = ['errors', 'brand', 'prefs', 'auth', 'sampleMode', 'sidebar', 'sessionTimeout', 'notices', 'stepUp', 'problem', 'pickedPerson'];

const ADMIN_STAFF_ROW = ['userId', 'displayName', 'title', 'phoneMasked', 'roles', 'status', 'enrolled', 'isSample', 'showUrl', 'lastSignInAt'];

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::actor(['ADM']);
    AccessFixtures::profile($this->admin, 'Sample Admin');
});

/** @return array<string, mixed> the props of an Inertia visit, after checking the component */
function adminStaffPage(mixed $test, string $url, string $component): array
{
    $response = $test->withHeaders(SettingsFixtures::inertia())->get($url);
    $response->assertOk();
    expect($response->json('component'))->toBe($component);
    $test->flushHeaders();

    return $response->json('props');
}

it('answers 404 for a patient id and a doctor id on every /admin/staff/{user} route', function (string $method, string $suffix): void {
    $patient = User::factory()->kind('patient')->withPhone()->create();
    $doctor = User::factory()->kind('doctor')->withPhone()->create();

    foreach ([$patient, $doctor] as $user) {
        $this->json($method, "/admin/staff/{$user->id}{$suffix}", ['reason' => 'Probe', 'phone' => '01712345678', 'phoneAgain' => '01712345678',
            'roles' => ['OPS'], 'rolesVersion' => 'x', 'bmdcNumber' => 'SAMPLE-1', 'version' => 'x', 'displayName' => 'Probe Name'])
            ->assertNotFound();
    }
})->with([
    ['GET', ''],
    ['PATCH', ''],
    ['PUT', '/bmdc'],
    ['POST', '/phone'],
    ['PUT', '/roles'],
    ['POST', '/lock'],
    ['POST', '/unlock'],
    ['POST', '/reset-second-step'],
    ['POST', '/reopen-invite'],
]);

it('lists staff and partner accounts only, with names, masked phones, roles and the enrolment state', function (): void {
    $ops = AccessFixtures::staff(['OPS'], 'Rahima Akter');
    $partner = AccessFixtures::staff(['PU'], 'Lab Desk', 'partner');
    $invited = AccessFixtures::staff(['FIN'], 'New Hire');
    AccessFixtures::notEnrolled($invited, $this->admin);
    User::factory()->kind('patient')->withPhone()->create();
    User::factory()->kind('doctor')->withPhone()->create();

    $props = adminStaffPage($this, '/admin/staff?limit=100', 'admin/staff/index');
    $rows = collect($props['staff']['data'])->keyBy('userId');

    expect(array_keys(array_diff_key($props, array_flip(ADMIN_STAFF_SHARED_PROPS))))->toEqualCanonicalizing(['staff', 'filters', 'roleOptions', 'actions'])
        ->and($rows->keys()->all())->toEqualCanonicalizing([$this->admin->id, $ops->id, $partner->id, $invited->id])
        ->and(array_keys($rows[$ops->id]))->toEqualCanonicalizing(ADMIN_STAFF_ROW)
        ->and($rows[$ops->id]['displayName'])->toBe('Rahima Akter')
        ->and($rows[$ops->id]['roles'])->toBe(['OPS'])
        ->and($rows[$ops->id]['status'])->toBe('active')
        ->and($rows[$ops->id]['enrolled'])->toBeTrue()
        ->and($rows[$ops->id]['phoneMasked'])->toMatch('/^\*{7}\d{3}$/')
        ->and($rows[$ops->id]['showUrl'])->toBe(url("/admin/staff/{$ops->id}"))
        ->and($rows[$invited->id]['enrolled'])->toBeFalse()
        ->and($props['actions']['invite'])->toBe(url('/admin/staff'))
        ->and($props['actions']['lock'][$ops->id])->toBe(url("/admin/staff/{$ops->id}/lock"))
        ->and(collect($props['roleOptions'])->pluck('code')->all())->toContain('OPS', 'FIN', 'CE', 'ML', 'APR', 'HW', 'ADM')
        ->and(collect($props['roleOptions'])->pluck('code')->all())->not->toContain('PAT')->not->toContain('DOC')->not->toContain('PU')
        ->and(collect($props['roleOptions'])->firstWhere('code', 'ADM')['needsEnrolment'])->toBeTrue()
        ->and(collect($props['roleOptions'])->firstWhere('code', 'OPS')['needsEnrolment'])->toBeFalse();
});

it('filters the list by role, by status and by a word of the name', function (): void {
    $ops = AccessFixtures::staff(['OPS'], 'Rahima Akter');
    $fin = AccessFixtures::staff(['FIN'], 'Karim Uddin');
    DB::table('users')->where('id', $fin->id)->update(['status' => 'locked']);

    $ids = fn (string $query): array => collect(adminStaffPage($this, "/admin/staff?{$query}", 'admin/staff/index')['staff']['data'])->pluck('userId')->all();

    expect($ids('filter[role]=OPS'))->toBe([$ops->id])
        ->and($ids('filter[status]=locked'))->toBe([$fin->id])
        ->and($ids('filter[q]=rahima'))->toBe([$ops->id]);
});

it('shows the list to OPS without the invite and without the detail page, which stays ADM only', function (): void {
    $ops = AccessFixtures::staff(['OPS'], 'Rahima Akter');
    AccessFixtures::signIn($ops);

    $props = adminStaffPage($this, '/admin/staff', 'admin/staff/index');

    expect($props['actions']['invite'])->toBeNull()
        ->and(collect($props['staff']['data'])->pluck('showUrl')->unique()->all())->toBe([null]);
    $this->withHeaders(SettingsFixtures::inertia())->get("/admin/staff/{$this->admin->id}")->assertForbidden();
});

it('refuses the list to a login without foundation.users.lock', function (): void {
    AccessFixtures::actor(['FIN']);

    $this->getJson('/admin/staff')->assertForbidden();
});

it('shows a staff member: profile with its version, roles with their set version, second step, the action URLs', function (): void {
    $ops = AccessFixtures::staff(['OPS'], 'Rahima Akter');
    $base = url("/admin/staff/{$ops->id}");

    $props = adminStaffPage($this, "/admin/staff/{$ops->id}", 'admin/staff/show');

    expect(array_keys(array_diff_key($props, array_flip(ADMIN_STAFF_SHARED_PROPS))))->toEqualCanonicalizing(
        ['profile', 'roles', 'roleOptions', 'secondStep', 'isSelf', 'needsApprover', 'approvals', 'write', 'actions'])
        ->and(array_keys($props['profile']))->toEqualCanonicalizing(['userId', 'displayName', 'title', 'bmdcNumber', 'phoneMasked', 'status', 'isSample', 'version'])
        ->and($props['profile']['version'])->toBe(AccessFixtures::profileVersion($ops))
        ->and($props['roles'])->toBe(['codes' => ['OPS'], 'rolesVersion' => AccessFixtures::rolesVersion($ops)])
        ->and($props['secondStep'])->toMatchArray(['method' => 'pin', 'enrolled' => true, 'enrolUntil' => null])
        ->and($props['isSelf'])->toBeFalse()
        ->and($props['needsApprover'])->toBeFalse()
        ->and($props['write'])->toBe(['stepUp' => true])
        ->and($props['actions'])->toMatchArray([
            'updateProfile' => $base, 'setBmdc' => "{$base}/bmdc", 'changePhone' => "{$base}/phone", 'setRoles' => "{$base}/roles",
            'lock' => "{$base}/lock", 'unlock' => null, 'resetSecondStep' => "{$base}/reset-second-step", 'reopenInvite' => null,
        ]);
});

it('closes the own-account actions on the own page, and marks an admin target as waiting for a second admin', function (): void {
    $self = adminStaffPage($this, "/admin/staff/{$this->admin->id}", 'admin/staff/show');
    $other = AccessFixtures::staff(['ADM'], 'Other Admin');
    $target = adminStaffPage($this, "/admin/staff/{$other->id}", 'admin/staff/show');

    expect($self['isSelf'])->toBeTrue()
        ->and($self['actions']['setBmdc'])->toBeNull()
        ->and($self['actions']['changePhone'])->toBeNull()
        ->and($self['actions']['setRoles'])->toBeNull()
        ->and($self['actions']['lock'])->toBeNull()
        ->and($target['needsApprover'])->toBeTrue()
        ->and($target['approvals'])->toBe([]);
});

it('locks and unlocks through the routes (WP-07 Actions), with a reason', function (): void {
    $ops = AccessFixtures::staff(['OPS'], 'Rahima Akter');

    $this->postJson("/admin/staff/{$ops->id}/lock", ['reason' => ''])->assertStatus(422);
    $this->postJson("/admin/staff/{$ops->id}/lock", ['reason' => 'Left the company'])->assertStatus(303);
    expect(User::query()->findOrFail($ops->id)->status)->toBe('locked');

    $this->postJson("/admin/staff/{$ops->id}/unlock", ['reason' => 'Came back'])->assertStatus(303);
    expect(User::query()->findOrFail($ops->id)->status)->toBe('active');
});

it('lets OPS lock no staff account (the WP-07 rule answers 404)', function (): void {
    $fin = AccessFixtures::staff(['FIN'], 'Karim Uddin');
    AccessFixtures::signIn(AccessFixtures::staff(['OPS'], 'Ops User'));

    $this->postJson("/admin/staff/{$fin->id}/lock", ['reason' => 'No'])->assertNotFound();
    expect(User::query()->findOrFail($fin->id)->status)->toBe('active');
});

it('resets a second step through the route; for an admin target it only asks a second admin (FIX-1)', function (): void {
    $ops = AccessFixtures::staff(['OPS'], 'Rahima Akter');
    $other = AccessFixtures::staff(['ADM'], 'Other Admin');
    $approver = AccessFixtures::staff(['ADM'], 'Approver Admin');

    $this->postJson("/admin/staff/{$ops->id}/reset-second-step", ['reason' => 'Lost phone'])->assertStatus(303);
    $this->postJson("/admin/staff/{$other->id}/reset-second-step", ['reason' => 'Lost phone', 'approverId' => $approver->id])->assertStatus(303);
    $this->postJson("/admin/staff/{$other->id}/reset-second-step", ['reason' => 'Lost phone'])->assertStatus(409)->assertJsonPath('code', 'approval_pending');

    expect(DB::table('user_two_factor')->where('user_id', $ops->id)->value('enrol_opened_by'))->toBe($this->admin->id)
        ->and(User::query()->findOrFail($other->id)->pin_hash)->not->toBeNull()
        ->and(DB::table('staff_approvals')->where('target_user_id', $other->id)->where('status', 'pending')->count())->toBe(1);
});

it('reopens an invite through the route and asks for the step-up there', function (): void {
    $invited = AccessFixtures::staff(['FIN'], 'New Hire');
    AccessFixtures::notEnrolled($invited, $this->admin);

    $this->postJson("/admin/staff/{$invited->id}/reopen-invite", ['reason' => 'Text missed'])->assertStatus(303);

    AccessFixtures::signIn($this->admin, stepUp: false);
    $this->postJson("/admin/staff/{$invited->id}/reopen-invite", ['reason' => 'Again'])->assertForbidden()->assertJsonPath('code', 'step_up_required');
    expect(AccessFixtures::audits('staff.invite_reopened'))->toHaveCount(1);
});

it('reads the list in a fixed number of queries, whatever the page size (no N+1)', function (): void {
    foreach (range(1, 6) as $n) {
        AccessFixtures::staff(['OPS', 'FIN'], "Staff {$n}");
    }
    $count = function (int $limit): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        adminStaffPage($this, "/admin/staff?limit={$limit}", 'admin/staff/index');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    // The first visit also fills the permission cache: warm it, then compare.
    $count(2);

    expect($count(2))->toBe($count(7));
});
