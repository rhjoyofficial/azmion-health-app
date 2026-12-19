<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Foundation\Actions\SetStaffBmdc;
use App\Modules\Foundation\Actions\UpdateStaffProfile;
use App\Modules\Foundation\Models\StaffProfile;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;

/*
 * Staff names (plan-WP-09 decision 35): ADM edits a staff member's display name and title (UpdateStaffProfile: a reason,
 * an audit row, the profile row's version with key user_id, decision 53). The table is whole-row guarded, so a saved
 * BMDC number makes an open name form stale (accepted; StaffBmdcTest holds the other way round). The database holds the
 * name rules (2 to 80 characters after trim) and the kinds (staff and partner only).
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::actor(['ADM']);
    $this->target = AccessFixtures::staff(['OPS'], 'Old Name');
});

function staffProfileSave(User $actor, User $target, string $name, ?string $title = null, ?string $version = null): string
{
    return app(UpdateStaffProfile::class)->handle($actor, $target, $name, $title, $version ?? AccessFixtures::profileVersion($target), 'Name corrected');
}

it('saves the name and title, trimmed, with the editor and an audit row with old and new name', function (): void {
    $before = AccessFixtures::profileVersion($this->target);

    $after = staffProfileSave($this->admin, $this->target, '  Rahima Akter  ', 'Operations officer');

    $profile = StaffProfile::query()->findOrFail($this->target->id);
    $audit = AccessFixtures::audits('staff.profile_changed');
    expect($profile->display_name)->toBe('Rahima Akter')
        ->and($profile->title)->toBe('Operations officer')
        ->and($profile->updated_by)->toBe($this->admin->id)
        ->and($after)->not->toBe($before)
        ->and($after)->toBe(AccessFixtures::profileVersion($this->target))
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->subject_type)->toBe('staff_profiles')
        ->and($audit[0]->subject_id)->toBe($this->target->id)
        ->and(json_decode((string) $audit[0]->before, true))->toMatchArray(['display_name' => 'Old Name'])
        ->and(json_decode((string) $audit[0]->after, true))->toMatchArray(['display_name' => 'Rahima Akter', 'title' => 'Operations officer']);
});

it('refuses a name save from a page opened before a BMDC save (whole-row version)', function (): void {
    $opened = AccessFixtures::profileVersion($this->target);
    app(SetStaffBmdc::class)->handle($this->admin, $this->target, 'SAMPLE-ML-0002', $opened, 'Number added');

    expect(AccessFixtures::problem(fn () => staffProfileSave($this->admin, $this->target, 'New Name', null, $opened)))->toBe(StaleWrite::CODE)
        ->and(StaffProfile::query()->findOrFail($this->target->id)->display_name)->toBe('Old Name');
});

it('refuses a second save from the same page inside one second (no sleep needed)', function (): void {
    $opened = AccessFixtures::profileVersion($this->target);
    staffProfileSave($this->admin, $this->target, 'First Save', null, $opened);

    expect(AccessFixtures::problem(fn () => staffProfileSave($this->admin, $this->target, 'Second Save', null, $opened)))->toBe(StaleWrite::CODE);
});

it('gives the first profile to a staff account that has none, from a page that had no version', function (): void {
    $bare = AccessFixtures::staff(['FIN'], null);

    app(UpdateStaffProfile::class)->handle($this->admin, $bare, 'Karim Uddin', null, null, 'First name');

    expect(StaffProfile::query()->findOrFail($bare->id)->display_name)->toBe('Karim Uddin')
        ->and(StaffProfile::query()->findOrFail($bare->id)->created_by)->toBe($this->admin->id);
});

it('keeps the profile to staff and partner accounts (the database refuses a patient or a doctor)', function (string $kind): void {
    $user = User::factory()->kind($kind)->withPhone()->create();

    expect(fn () => AccessFixtures::profile($user, 'Not Staff'))->toThrow(QueryException::class);
})->with(['patient', 'doctor']);

it('names the length rule (2 to 80 after trim) as a form error, through PATCH /admin/staff/{user}', function (): void {
    $url = "/admin/staff/{$this->target->id}";
    $version = AccessFixtures::profileVersion($this->target);

    $this->patchJson($url, ['displayName' => 'A', 'title' => null, 'version' => $version, 'reason' => 'Short'])
        ->assertStatus(422)->assertJsonValidationErrors('displayName');
    $this->patchJson($url, ['displayName' => str_repeat('x', 81), 'title' => null, 'version' => $version, 'reason' => 'Long'])
        ->assertStatus(422)->assertJsonValidationErrors('displayName');
    $this->patchJson($url, ['displayName' => 'Rahima Akter', 'title' => 'Lead', 'version' => $version, 'reason' => ''])
        ->assertStatus(422)->assertJsonValidationErrors('reason');
    $this->patchJson($url, ['displayName' => 'Rahima Akter', 'title' => 'Lead', 'version' => $version, 'reason' => 'Corrected'])
        ->assertStatus(303);
    $this->patchJson($url, ['displayName' => 'Other', 'title' => null, 'version' => $version, 'reason' => 'Old page'])
        ->assertStatus(409)->assertJsonPath('code', StaleWrite::CODE);

    expect(DB::table('staff_profiles')->where('user_id', $this->target->id)->value('display_name'))->toBe('Rahima Akter');
});
