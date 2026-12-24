<?php

declare(strict_types=1);

use App\Modules\Doctors\Jobs\ShiftTickJob;
use App\Modules\Doctors\Models\Doctor;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\JourneyFixtures as Journey;

/*
 * Duty and the weekly plan of the same doctor (plan-WP-11 decisions 40 to 45, 57): a published shift takes the free times
 * inside it, a cancelled one gives them back, and a swap moves the seat, the free times and the messages together.
 */

const WP11JS_WEEK = '/admin/roster?week=2027-01-18';

beforeEach(function (): void {
    $this->clock = Journey::boot();
    $this->admin = AccessFixtures::staff(['ADM'], 'Admin One');
    $this->ops = AccessFixtures::staff(['OPS'], 'Planner One');
    $this->boss = Journey::doctor('Boss Doctor');
    $this->duty = Journey::doctor('Duty Doctor');
    $this->mate = Journey::doctor('Mate Doctor');
    // The roles come from an admin, through the page of each doctor.
    Journey::asStaff($this->admin);
    foreach ([[$this->boss, ['SUP']], [$this->duty, ['DUT']], [$this->mate, ['DUT']]] as [$doctor, $roles]) {
        $tab = Journey::open("/admin/doctors/{$doctor->id}?tab=duty", 'admin/doctors/show')['duty'];
        Journey::press('PUT', $tab['saveRoles']['url'], ['roles' => $roles, 'expected' => $tab['rolesVersion'], 'reason' => 'New on the roster']);
    }
});

/** The one shift of the week on the page of operations. @return array<string, mixed> */
function wp11js_row(): array
{
    Journey::asStaff(test()->ops);

    return Journey::open(WP11JS_WEEK, 'admin/roster/index')['shifts'][0];
}

/** Operations plan 10:00 to 14:00 on Tuesday 19 January, with the boss and the duty doctor on it. */
function wp11js_draft(): void
{
    Journey::asStaff(test()->ops);
    Journey::press('POST', Journey::open(WP11JS_WEEK, 'admin/roster/index')['actions']['createShift'],
        ['kind' => 'instant_gp', 'speciality_id' => null, 'starts_at' => '2027-01-19 10:00', 'ends_at' => '2027-01-19 14:00', 'reason' => 'Tuesday']);
    foreach ([[test()->boss, 'supervisor'], [test()->duty, 'duty_doctor']] as [$doctor, $role]) {
        $row = wp11js_row();
        Journey::press('POST', $row['actions']['addMember'], ['doctor_id' => $doctor->id, 'role' => $role, 'reason' => 'Tuesday', 'version' => $row['version']]);
    }
}

function wp11js_publish(): void
{
    $row = wp11js_row();
    Journey::press('POST', $row['actions']['publish'], ['confirm' => true, 'reason' => 'Tuesday', 'version' => $row['version']]);
}

/** @return array<string, mixed> the own page of this doctor, in the week of the shift */
function wp11js_own(Doctor $doctor): array
{
    Journey::asDoctor($doctor);

    return Journey::open('/console/shifts?week=2027-01-18', 'console/shifts/index');
}

it('publishes a shift over a weekly plan, and a cancelled shift gives the times back', function (): void {
    Journey::savePlan($this->duty, Journey::everyDay('09:00', '11:00'));
    $tuesday = fn (): array => CalendarFixtures::starts($this->duty->id, '2027-01-19');
    expect($tuesday())->toBe(['09:00', '09:30', '10:00', '10:30']);
    wp11js_draft();

    // A draft is a plan of the office: the doctor sees nothing and loses nothing.
    expect(wp11js_own($this->duty)['shifts'])->toBe([])->and($tuesday())->toHaveCount(4)
        ->and(Journey::told($this->duty))->toBe(['doctor.duty_roles_changed']);
    $row = wp11js_row();
    expect($row['freeTimesRemoved'])->toBe([['doctorName' => 'Dr. Duty Doctor', 'count' => 2]]);
    $input = ['confirm' => false, 'reason' => 'Tuesday', 'version' => $row['version']];
    Journey::refused('confirm_free_times', 'POST', $row['actions']['publish'], $input, 422);

    // A patient takes one of these times while the planner reads the question.
    CalendarFixtures::hold($held = CalendarFixtures::slotAt($this->duty->id, '2027-01-19 10:30'));
    Journey::refused('slot_clash', 'POST', $row['actions']['publish'], [...$input, 'confirm' => true], 422);
    expect(CalendarFixtures::state($held))->toBe(['held', 'open'])->and(wp11js_row()['isPublished'])->toBeFalse();
    CalendarFixtures::release($held);

    Journey::press('POST', $row['actions']['publish'], [...$input, 'confirm' => true]);
    Journey::refused('stale_write', 'POST', $row['actions']['publish'], [...$input, 'confirm' => true]);
    $live = wp11js_row();
    expect([$live['isPublished'], $live['actions']['publish'], $live['freeTimesRemoved']])->toBe([true, null, []]);
    Journey::refused('already_published', 'POST', $row['actions']['publish'], [...$input, 'confirm' => true, 'version' => $live['version']]);

    expect($tuesday())->toBe(['09:00', '09:30'])
        ->and(Journey::told($this->duty))->toBe(['doctor.duty_roles_changed', 'doctor.shift_published'])
        ->and(Journey::told($this->boss))->toBe(['doctor.duty_roles_changed', 'doctor.shift_published']);
    $own = wp11js_own($this->duty);
    expect($own['shifts'][0]['supervisorName'])->toBe('Dr. Boss Doctor')
        ->and([$own['duty']['isOnShift'], $own['duty']['blockedBy']])->toBe([false, 'not_on_shift'])
        ->and($own['supervised'])->toBe([]);
    // A new week plan does not sell the hours of the duty.
    Journey::savePlan($this->duty, Journey::everyDay('09:00', '12:00'));
    expect($tuesday())->toBe(['09:00', '09:30']);

    // Cancelled: the free times of the plan as it is now come back, for the public as well.
    $live = wp11js_row();
    Journey::press('POST', $live['actions']['cancel'], ['reason' => 'Too few patients', 'version' => $live['version']]);
    Journey::refused('stale_write', 'POST', $live['actions']['cancel'], ['reason' => 'Too few patients', 'version' => $live['version']]);
    expect($tuesday())->toBe(['09:00', '09:30', '10:00', '10:30', '11:00', '11:30'])
        ->and(Journey::told($this->duty))->toBe(['doctor.duty_roles_changed', 'doctor.shift_published', 'doctor.shift_cancelled']);
    expect(wp11js_own($this->duty)['duty']['isOnShift'])->toBeFalse();
    Journey::keepsPrivate('1700999888', 'Duty Doctor');
});

it('lets the doctor go on duty when the shift has begun, and off with its end', function (): void {
    wp11js_draft();
    wp11js_publish();
    Journey::at('2027-01-19 09:59');
    Journey::night(new ShiftTickJob);
    expect(wp11js_own($this->duty)['duty']['setUrl'])->toBeNull();

    Journey::at('2027-01-19 10:01');
    Journey::night(new ShiftTickJob);
    $duty = wp11js_own($this->duty)['duty'];
    Journey::press('POST', $duty['setUrl'], ['status' => 'available']);
    Journey::press('POST', $duty['setUrl'], ['status' => 'available']);
    expect(wp11js_own($this->duty)['duty']['availability'])->toBe('available')
        // On the shift that runs, operations change no hours and cancel nothing.
        ->and(wp11js_row()['actions']['cancel'])->toBeNull();

    Journey::at('2027-01-19 14:01');
    Journey::night(new ShiftTickJob);
    $own = wp11js_own($this->duty);
    expect([$own['duty']['isOnShift'], $own['duty']['setUrl'], $own['shifts'][0]['shift']['status']])->toBe([false, null, 'closed'])
        ->and($own['shifts'][0]['requestSwapUrl'])->toBeNull();
});

it('swaps a duty: asked, accepted, approved, and the free times of both follow the seat', function (): void {
    Journey::savePlan($this->duty, Journey::everyDay('10:00', '11:00'));
    Journey::savePlan($this->mate, Journey::everyDay('13:00', '15:00'));
    wp11js_draft();
    wp11js_publish();
    $tuesday = fn (Doctor $doctor): array => CalendarFixtures::starts($doctor->id, '2027-01-19');
    expect([$tuesday($this->duty), $tuesday($this->mate)])->toBe([[], ['13:00', '13:30', '14:00', '14:30']]);

    $own = wp11js_own($this->duty);
    expect($own['colleagues'])->toBe([['doctorId' => $this->mate->id, 'name' => 'Dr. Mate Doctor', 'roles' => ['duty_doctor']]]);
    $ask = ['kind' => 'swap', 'to_doctor_id' => $this->mate->id, 'note' => 'My exam is that day'];
    Journey::press('POST', $own['shifts'][0]['requestSwapUrl'], $ask);
    Journey::refused('swap_open', 'POST', $own['shifts'][0]['requestSwapUrl'], $ask);
    $mine = wp11js_own($this->duty)['shifts'][0];
    expect([$mine['swapRequest']['status'], $mine['swapRequest']['colleagueName'], $mine['swapRequest']['colleagueAnswer'], $mine['requestSwapUrl']])
        ->toBe(['open', 'Dr. Mate Doctor', 'waiting', null])
        // Nobody can decide before the colleague has said yes, and nothing has moved.
        ->and(wp11js_own($this->boss)['swapDecisions'][0]['decideUrl'])->toBeNull()
        ->and($tuesday($this->mate))->toHaveCount(4);

    $question = wp11js_own($this->mate)['swapAsks'][0];
    expect([$question['requesterName'], $question['note'], $question['role']])->toBe(['Dr. Duty Doctor', 'My exam is that day', 'duty_doctor']);
    Journey::press('POST', $question['answerUrl'], ['answer' => 'accept', 'version' => $question['version']]);
    Journey::refused('swap_already_answered', 'POST', $question['answerUrl'], ['answer' => 'decline', 'version' => $question['version']]);

    // The supervisor and operations have it open at the same time; the supervisor is first.
    Journey::asStaff($this->ops);
    $office = Journey::open(WP11JS_WEEK.'&tab=swap_requests', 'admin/roster/index')['swapRequests'][0];
    $row = wp11js_own($this->boss)['swapDecisions'][0];
    expect([$row['colleagueAnswer'], $row['needsColleague'], $office['id']])->toBe(['accepted', false, $row['id']]);
    Journey::press('POST', $row['decideUrl'], ['decision' => 'approve', 'version' => $row['version']]);
    Journey::refused('swap_already_decided', 'POST', $row['decideUrl'], ['decision' => 'approve', 'version' => $row['version']]);
    Journey::asStaff($this->ops);
    Journey::refused('swap_already_decided', 'POST', $office['decideUrl'], ['decision' => 'decline', 'reason' => 'No', 'version' => $office['version']]);

    // The seat, the free times, both pages and the messages say the same.
    expect(array_column(wp11js_row()['seats'], 'doctorName'))->toEqualCanonicalizing(['Dr. Boss Doctor', 'Dr. Mate Doctor'])
        ->and($tuesday($this->duty))->toBe(['10:00', '10:30'])
        ->and($tuesday($this->mate))->toBe(['14:00', '14:30'])
        ->and(wp11js_own($this->duty)['shifts'])->toBe([])
        ->and(wp11js_own($this->mate)['shifts'])->toHaveCount(1)
        ->and(wp11js_own($this->mate)['swapAsks'])->toBe([]);
    expect(array_slice(Journey::told($this->duty), 2))->toBe(['doctor.shift_swap_answered', 'doctor.shift_swap_decided', 'doctor.shift_cancelled'])
        ->and(array_slice(Journey::told($this->mate), 1))->toBe(['doctor.shift_swap_asked', 'doctor.shift_swap_decided', 'doctor.shift_published'])
        ->and(Journey::told($this->ops))->toContain('staff.shift_swap_waiting')
        ->and(Journey::told($this->boss))->toContain('staff.shift_swap_waiting');

    // The new one goes on duty, the old one cannot.
    Journey::at('2027-01-19 10:01');
    Journey::night(new ShiftTickJob);
    Journey::press('POST', wp11js_own($this->mate)['duty']['setUrl'], ['status' => 'available']);
    expect(wp11js_own($this->duty)['duty']['blockedBy'])->toBe('not_on_shift');
    Journey::keepsPrivate('My exam is that day', '1700999888');
});
