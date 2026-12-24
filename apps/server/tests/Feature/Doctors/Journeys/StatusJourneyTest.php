<?php

declare(strict_types=1);

use App\Modules\Doctors\Jobs\GenerateSlotsJob;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\JourneyFixtures as Journey;
use Tests\Support\RosterFixtures;
use Tests\Support\ScheduleFixtures;

/*
 * The status of a doctor reaches every other group (plan-WP-11 decisions 23, 31, 36, 45, 57, 58): suspended and brought back
 * while a patient holds a time, and gone for good with something open in every list.
 */

beforeEach(function (): void {
    $this->clock = Journey::boot();
    $this->lead = AccessFixtures::staff(['ML'], 'Reviewer One');
    $this->admin = AccessFixtures::staff(['ADM'], 'Admin One');
    $this->ops = AccessFixtures::staff(['OPS'], 'Planner One');
});

afterEach(fn () => ApplyFixtures::forgetObjects());

/** The status card of AD-12, as the medical lead has it open. @return array<string, mixed> */
function wp11js_card(string $doctorId): array
{
    Journey::asStaff(test()->lead);

    return Journey::open("/admin/doctors/{$doctorId}", 'admin/doctors/show');
}

/** @param  array<string, mixed>  $page */
function wp11js_status(array $page, string $action, string $reason = 'A complaint is being read'): array
{
    return ['version' => $page['version'], 'action' => $action, 'reason' => $reason];
}

it('suspends a doctor while a patient holds a time, and brings everything back that nobody took', function (): void {
    $doctor = Journey::doctor('Paused Doctor', ['DUT']);
    $boss = Journey::doctor('Boss Doctor', ['SUP']);
    Journey::savePlan($doctor, Journey::everyDay('18:00', '19:00'));
    // On duty at this moment.
    RosterFixtures::live($boss, [$doctor], '2027-01-15 10:00', '2027-01-15 16:00');
    Journey::asDoctor($doctor);
    $duty = Journey::open('/console/shifts?week=2027-01-11', 'console/shifts/index')['duty'];
    Journey::press('POST', $duty['setUrl'], ['status' => 'available']);
    CalendarFixtures::hold($held = CalendarFixtures::slotAt($doctor->id, '2027-01-18 18:00'));
    CalendarFixtures::hold($released = CalendarFixtures::slotAt($doctor->id, '2027-01-18 18:30'));
    $open = CalendarFixtures::starts($doctor->id);

    $page = wp11js_card($doctor->id);
    expect($page['status']['allowed'])->toBe(['suspend', 'hide', 'mark_left']);
    Journey::press('PATCH', $page['status']['save']['url'], wp11js_status($page, 'suspend'));
    Journey::refused('stale_write', 'PATCH', $page['status']['save']['url'], wp11js_status($page, 'suspend'));
    $now = wp11js_card($doctor->id);
    Journey::refused('status_not_possible', 'PATCH', $page['status']['save']['url'], wp11js_status($now, 'suspend'));

    expect(Journey::card($doctor))->toBeNull()
        ->and(CalendarFixtures::starts($doctor->id))->toBe([])
        ->and(CalendarFixtures::state($held))->toBe(['held', 'blocked'])
        ->and(Journey::told($doctor))->toBe(['doctor.status_suspended']);

    // The hold of one patient runs out while the doctor is suspended: nobody else gets that time.
    CalendarFixtures::release($released);
    Journey::night(new GenerateSlotsJob);
    expect(CalendarFixtures::state($released)[0])->toBe('blocked')
        ->and(CalendarFixtures::starts($doctor->id))->toBe([]);

    // The doctor sees it, is off duty and cannot go on, and may put the week in order meanwhile.
    Journey::asDoctor($doctor);
    $own = Journey::open('/console/shifts?week=2027-01-11', 'console/shifts/index');
    expect($own['duty']['availability'])->toBe('off')
        ->and(Journey::open('/console/application', 'console/application/status')['status'])->toBe('suspended');
    $again = $this->postJson('/console/duty/status', ['status' => 'available']);
    expect($again->status())->toBeGreaterThanOrEqual(400)
        ->and(RosterFixtures::seat(DutyShift::query()->sole(), $doctor)->availability)->toBe('off');
    Journey::savePlan($doctor, [...Journey::everyDay('18:00', '19:00'), ScheduleFixtures::block(7, '08:00', '09:00')]);
    expect(CalendarFixtures::starts($doctor->id))->toBe([]);

    // Operations cannot seat a suspended doctor.
    Journey::asStaff($this->ops);
    expect(array_column(Journey::open('/admin/roster?week=2027-01-18', 'admin/roster/index')['seatChoices'], 'doctorId'))->toBe([$boss->id]);

    // Back: the old times, the one that ran out, and the new Sunday morning; the patient's own time as it was.
    $page = wp11js_card($doctor->id);
    Journey::press('PATCH', $page['status']['save']['url'], wp11js_status($page, 'reinstate', 'The complaint is closed'));
    $after = CalendarFixtures::starts($doctor->id);
    expect(array_values(array_diff($open, $after)))->toBe([])
        ->and($after)->toContain('2027-01-18 18:30')->toContain('2027-01-17 08:00')->not->toContain('2027-01-18 18:00')
        ->and(CalendarFixtures::state($held))->toBe(['held', 'open'])
        ->and(Journey::nextFree($doctor))->toBe('2027-01-15 18:00')
        ->and(Journey::told($doctor))->toBe(['doctor.status_suspended', 'doctor.status_reinstated']);
    // Duty is the doctor's own switch.
    Journey::asDoctor($doctor);
    $duty = Journey::open('/console/shifts?week=2027-01-11', 'console/shifts/index')['duty'];
    expect([$duty['availability'], $duty['blockedBy']])->toBe(['off', null]);

    $audit = AccessFixtures::audits('doctor.status_changed');
    expect(array_column($audit, 'reason'))->toBe(['A complaint is being read', 'The complaint is closed'])
        ->and(array_column($audit, 'actor_user_id'))->toBe([$this->lead->id, $this->lead->id]);
    Journey::keepsPrivate('1700999888');
});

it('lets a doctor leave with something open in every list, and leaves nothing behind that waits for them', function (): void {
    $doctor = Journey::doctor('Leaving Doctor', ['DUT', 'SUP']);
    $boss = Journey::doctor('Boss Doctor', ['SUP']);
    $mate = Journey::doctor('Mate Doctor', ['DUT']);
    Journey::savePlan($doctor, Journey::everyDay('18:00', '19:00'));
    CalendarFixtures::hold($held = CalendarFixtures::slotAt($doctor->id, '2027-01-18 18:00'));
    $duty = RosterFixtures::live($boss, [$doctor, $mate], '2027-01-19 09:00', '2027-01-19 15:00');
    $led = RosterFixtures::live($doctor, [$mate], '2027-01-20 09:00', '2027-01-20 15:00');

    // Something waits everywhere: a swap, a fee offer, a renewal, a new public text.
    Journey::asDoctor($doctor);
    $shift = collect(Journey::open('/console/shifts?week=2027-01-18', 'console/shifts/index')['shifts'])->firstWhere('shift.id', $duty->id);
    Journey::press('POST', $shift['requestSwapUrl'], ['kind' => 'give_up', 'to_doctor_id' => null, 'note' => 'My mother is ill']);
    Journey::press('POST', Journey::open('/console/fee-offers', 'console/fee-offers/index')['actions']['propose'], ['mode' => 'video', 'fee_taka' => 900, 'note' => 'After ten years']);
    $papers = Journey::open('/console/credentials', 'console/credentials/index');
    $old = collect($papers['credentials'])->firstWhere('typeCode', 'bmdc_registration');
    Journey::press('POST', $papers['actions']['upload'], ['type' => 'bmdc_registration', 'number' => 'SAMPLE-PAPER-77', 'issued_on' => '2027-01-10',
        'replaces_id' => $old['id'], 'files' => [ApplyFixtures::upload(ApplyFixtures::picture())]]);
    Journey::press('POST', Journey::open('/console/profile', 'console/profile/edit')['actions']['submitChange'], ['bio_en' => 'New words', 'bio_bn' => null]);

    // The doctor still leads a shift: first another supervisor.
    $page = wp11js_card($doctor->id);
    expect(array_column($page['status']['supervisedShifts'], 'id'))->toBe([$led->id]);
    Journey::refused('supervises_shifts', 'PATCH', $page['status']['save']['url'], wp11js_status($page, 'mark_left', 'Moves abroad'));
    Journey::asStaff($this->ops);
    $row = collect(Journey::open('/admin/roster?week=2027-01-18', 'admin/roster/index')['shifts'])->firstWhere('shift.id', $led->id);
    Journey::press('POST', $row['actions']['addMember'], ['doctor_id' => $boss->id, 'role' => 'supervisor', 'reason' => 'Leaves us', 'version' => $row['version']]);

    $page = wp11js_card($doctor->id);
    expect($page['status']['supervisedShifts'])->toBe([]);
    Journey::press('PATCH', $page['status']['save']['url'], wp11js_status($page, 'mark_left', 'Moves abroad'));
    Journey::refused('stale_write', 'PATCH', $page['status']['save']['url'], wp11js_status($page, 'mark_left', 'Moves abroad'));
    $gone = wp11js_card($doctor->id);
    expect([$gone['doctor']['status'], $gone['status']['allowed']])->toBe(['left', []]);
    Journey::refused('status_not_possible', 'PATCH', $page['status']['save']['url'], wp11js_status($gone, 'reinstate', 'Is back'));

    // Nothing to sell; the patient keeps the time until WP-12 moves it, and once released nobody gets it.
    expect(Journey::card($doctor))->toBeNull()
        ->and(CalendarFixtures::starts($doctor->id))->toBe([])
        ->and(CalendarFixtures::state($held))->toBe(['held', 'void'])
        ->and(DB::table('schedule_templates')->where('doctor_id', $doctor->id)->count())->toBe(0);
    CalendarFixtures::release($held);
    Journey::night(new GenerateSlotsJob);
    expect(CalendarFixtures::starts($doctor->id))->toBe([])->and(CalendarFixtures::state($held)[0])->toBe('void');

    // No list of the office waits for the doctor any more.
    foreach (['renewals' => 'renewals', 'profile_changes' => 'profileChanges', 'documents_missing' => 'documentsMissing'] as $tab => $list) {
        expect(Journey::waiting($tab, $list, 'Leaving Doctor'))->toBeNull($tab);
    }
    expect(DoctorCredential::query()->where('doctor_id', $doctor->id)->count())->toBe(0);
    Journey::asStaff($this->admin);
    $fees = Journey::open("/admin/doctors/{$doctor->id}?tab=fees", 'admin/doctors/show')['fees'];
    expect([$fees['threads'], $fees['actions']['setFee'], $fees['actions']['makeOffer'], $fees['actions']['answerOffer']])->toBe([[], null, null, null]);
    Journey::asStaff($this->ops);
    $roster = Journey::open('/admin/roster?week=2027-01-18&tab=swap_requests', 'admin/roster/index');
    expect($roster['swapRequests'])->toBe([])
        ->and(array_column($roster['seatChoices'], 'name'))->not->toContain('Dr. Leaving Doctor');
    foreach ($roster['shifts'] as $row) {
        expect(array_column($row['seats'], 'doctorName'))->not->toContain('Dr. Leaving Doctor')->not->toContain('Leaving Doctor');
    }
    $request = DutyShiftSwapRequest::query()->sole();
    expect([$request->status, $request->note])->toBe(['closed', null]);

    // The colleague's week is as it was, under the new supervisor; the one who left has no way in.
    Journey::asDoctor($mate);
    $shifts = Journey::open('/console/shifts?week=2027-01-18', 'console/shifts/index');
    expect($shifts['shifts'])->toHaveCount(2)
        ->and(array_unique(array_column($shifts['shifts'], 'supervisorName')))->toBe(['Dr. Boss Doctor'])
        ->and(array_column($shifts['colleagues'], 'doctorId'))->not->toContain($doctor->id);
    auth()->logout();
    $this->flushSession();
    $this->clock->advance('1 hour');
    FlowsFixtures::webSignIn($doctor->user, 'console');
    foreach (['/console/schedule', '/console/shifts', '/console/credentials', '/console/profile'] as $url) {
        expect(ApplyFixtures::page($url)->getStatusCode())->not->toBe(200, $url);
    }

    Journey::keepsPrivate('My mother is ill', 'After ten years', 'New words', 'SAMPLE-PAPER-77', '1700999888');
});
