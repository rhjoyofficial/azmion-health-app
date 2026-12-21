<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Core\RuleSets\Contracts\NamedClinicians;
use App\Models\User;
use App\Modules\Foundation\Actions\RevokeRole;
use App\Modules\Foundation\Actions\SetStaffBmdc;
use App\Modules\Foundation\Actions\UpdateStaffProfile;
use App\Modules\Foundation\Models\StaffProfile;
use App\Modules\Foundation\Support\NamedMedicalLeads;
use App\Modules\Foundation\Support\StaffBmdcReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\AccessFixtures;

/*
 * The BMDC number of a staff member (plan-WP-09 decision 35, review R18): half of the right to author and publish
 * clinical rules (decision 15), so it is changed only by SetStaffBmdc (PUT /admin/staff/{user}/bmdc): ADM, a fresh
 * step-up, a reason, never on one's own profile (403 cannot_change_own_bmdc), the profile version, an audit row and a
 * notice to every admin. Sample rule as for doctors: a real-looking number is refused for a sample user and while
 * sample mode is on. StaffBmdcReader::keyFor() gives the number reduced to letters and digits (plan-WP-11 item 9.1).
 * NamedMedicalLeads is the real NamedClinicians: an active ML grant AND a number that does not start with SAMPLE-.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::actor(['ADM']);
    $this->target = AccessFixtures::staff(['ML'], 'Dr Lead');
});

function staffBmdcSave(User $actor, User $target, ?string $number, ?string $version = null, string $reason = 'Registration checked'): string
{
    return app(SetStaffBmdc::class)->handle($actor, $target, $number, $version ?? AccessFixtures::profileVersion($target), $reason);
}

function staffBmdcOf(User $user): ?string
{
    $number = DB::table('staff_profiles')->where('user_id', $user->id)->value('bmdc_number');

    return is_string($number) ? $number : null;
}

it('sets a real number outside sample mode, in upper case, with an audit row and a notice to every admin', function (): void {
    AccessFixtures::sampleModeOff();
    $other = AccessFixtures::staff(['ADM'], 'Second Admin');

    staffBmdcSave($this->admin, $this->target, ' a-12345 ');

    $audit = AccessFixtures::audits('staff.bmdc_changed');
    expect(staffBmdcOf($this->target))->toBe('A-12345')
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->subject_id)->toBe($this->target->id)
        ->and($audit[0]->reason)->toBe('Registration checked')
        ->and(json_decode((string) $audit[0]->after, true))->toMatchArray(['bmdc_number' => 'A-12345'])
        ->and(AccessFixtures::notices($this->admin, 'security.staff_bmdc_changed'))->toBe(1)
        ->and(AccessFixtures::notices($other, 'security.staff_bmdc_changed'))->toBe(1);
});

it('clears the number when it is sent empty', function (): void {
    staffBmdcSave($this->admin, $this->target, 'SAMPLE-ML-0001');
    staffBmdcSave($this->admin, $this->target, '');

    expect(staffBmdcOf($this->target))->toBeNull();
});

it('never changes the own number of the admin (403 cannot_change_own_bmdc)', function (): void {
    AccessFixtures::profile($this->admin, 'Admin Self');

    expect(AccessFixtures::problem(fn () => staffBmdcSave($this->admin, $this->admin, 'SAMPLE-ADM-1')))->toBe('cannot_change_own_bmdc')
        ->and(staffBmdcOf($this->admin))->toBeNull();
});

it('refuses a real-looking number while sample mode is on, and for a sample user always', function (): void {
    expect(AccessFixtures::problem(fn () => staffBmdcSave($this->admin, $this->target, 'A-12345')))->toBe('bmdc_sample_only')
        ->and(staffBmdcOf($this->target))->toBeNull();

    AccessFixtures::sampleModeOff();
    DB::table('users')->where('id', $this->target->id)->update(['is_sample' => true]);
    $sampleUser = User::query()->findOrFail($this->target->id);

    expect(AccessFixtures::problem(fn () => staffBmdcSave($this->admin, $sampleUser, 'A-12345')))->toBe('bmdc_sample_only')
        ->and(AccessFixtures::problem(fn () => staffBmdcSave($this->admin, $sampleUser, 'SAMPLE-ML-0009')))->toBeNull()
        ->and(staffBmdcOf($sampleUser))->toBe('SAMPLE-ML-0009');
});

it('refuses a number of the wrong shape', function (string $number): void {
    expect(AccessFixtures::problem(fn () => staffBmdcSave($this->admin, $this->target, $number)))->toBe('bmdc_invalid');
})->with(['AB', 'A_123', 'SAMPLE ML 1', str_repeat('A', 21)]);

it('refuses a number save from a page opened before a name save (whole-row version)', function (): void {
    $opened = AccessFixtures::profileVersion($this->target);
    app(UpdateStaffProfile::class)->handle($this->admin, $this->target, 'Dr Lead Renamed', null, $opened, 'Spelling');

    expect(AccessFixtures::problem(fn () => staffBmdcSave($this->admin, $this->target, 'SAMPLE-ML-0003', $opened)))->toBe(StaleWrite::CODE)
        ->and(staffBmdcOf($this->target))->toBeNull();
});

it('asks for a fresh step-up and a reason', function (): void {
    expect(fn () => staffBmdcSave($this->admin, $this->target, 'SAMPLE-ML-0004', null, ''))->toThrow(ValidationException::class);

    AccessFixtures::signIn($this->admin, stepUp: false);
    expect(AccessFixtures::problem(fn () => staffBmdcSave($this->admin, $this->target, 'SAMPLE-ML-0004')))->toBe('step_up_required')
        ->and(staffBmdcOf($this->target))->toBeNull();
});

it('reads the number for WP-11 as letters and digits in upper case, or null', function (): void {
    AccessFixtures::sampleModeOff();
    staffBmdcSave($this->admin, $this->target, 'a-12-345');
    $noNumber = AccessFixtures::staff(['OPS'], 'No Number');
    $noProfile = AccessFixtures::staff(['OPS'], null);
    $reader = app(StaffBmdcReader::class);

    expect($reader->keyFor($this->target))->toBe('A12345')
        ->and($reader->keyFor($noNumber))->toBeNull()
        ->and($reader->keyFor($noProfile))->toBeNull();
});

it('names a medical lead only with an active ML grant and a number that is not a sample number', function (): void {
    AccessFixtures::sampleModeOff();
    $leads = app(NamedClinicians::class);
    $sampleLead = AccessFixtures::staff(['ML'], 'Sample Lead', bmdc: 'SAMPLE-ML-0001');
    $opsWithNumber = AccessFixtures::staff(['OPS'], 'Ops With Number', bmdc: 'B-55555');

    expect($leads)->toBeInstanceOf(NamedMedicalLeads::class)
        ->and($leads->isNamedMedicalLead($this->target->id))->toBeFalse();

    staffBmdcSave($this->admin, $this->target, 'A-12345');

    expect($leads->isNamedMedicalLead($this->target->id))->toBeTrue()
        ->and($leads->isNamedMedicalLead($sampleLead->id))->toBeFalse()
        ->and($leads->isNamedMedicalLead($opsWithNumber->id))->toBeFalse()
        ->and($leads->isNamedMedicalLead($this->admin->id))->toBeFalse();

    app(RevokeRole::class)->handle($this->target, 'ML');
    expect($leads->isNamedMedicalLead($this->target->id))->toBeFalse();
});

it('sets the number through PUT /admin/staff/{user}/bmdc, never on the own profile', function (): void {
    AccessFixtures::profile($this->admin, 'Admin Self');

    $this->putJson("/admin/staff/{$this->target->id}/bmdc", [
        'bmdcNumber' => 'SAMPLE-ML-0005', 'version' => AccessFixtures::profileVersion($this->target), 'reason' => 'Added',
    ])->assertStatus(303);
    $this->putJson("/admin/staff/{$this->admin->id}/bmdc", [
        'bmdcNumber' => 'SAMPLE-ADM-0001', 'version' => AccessFixtures::profileVersion($this->admin), 'reason' => 'Self',
    ])->assertForbidden()->assertJsonPath('code', 'cannot_change_own_bmdc');

    expect(StaffProfile::query()->findOrFail($this->target->id)->bmdc_number)->toBe('SAMPLE-ML-0005');
});
