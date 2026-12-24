<?php

declare(strict_types=1);

use App\Modules\Doctors\Jobs\ExpireCredentialsJob;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\JourneyFixtures as Journey;
use Tests\Support\RosterFixtures;

/*
 * Two things at once (plan-WP-11 decisions 17, 23, 29, 45): one group is in the middle of something while another one takes
 * the doctor away from it.
 */

beforeEach(function (): void {
    $this->clock = Journey::boot();
    $this->lead = AccessFixtures::staff(['ML'], 'Reviewer One');
    $this->admin = AccessFixtures::staff(['ADM'], 'Admin One');
    $this->ops = AccessFixtures::staff(['OPS'], 'Planner One');
});

afterEach(fn () => ApplyFixtures::forgetObjects());

/** The medical lead changes the status of this doctor on AD-12. */
function wp11js_set(Doctor $doctor, string $action): void
{
    Journey::asStaff(test()->lead);
    $page = Journey::open("/admin/doctors/{$doctor->id}", 'admin/doctors/show');
    Journey::press('PATCH', $page['status']['save']['url'], ['version' => $page['version'], 'action' => $action, 'reason' => 'As agreed']);
}

/** The own week of the shift. @return array<string, mixed> */
function wp11js_week(Doctor $doctor): array
{
    Journey::asDoctor($doctor);

    return Journey::open('/console/shifts?week=2027-01-18', 'console/shifts/index');
}

/** DUT asks a colleague to take the seat of Tuesday. @return array{Doctor, Doctor, Doctor} who asks, who is asked, the supervisor */
function wp11js_asked(string $validUntil = '2030-12-31'): array
{
    $asks = Journey::doctor('Asking Doctor', ['DUT']);
    $named = Journey::doctor('Named Doctor', ['DUT'], $validUntil);
    $boss = Journey::doctor('Boss Doctor', ['SUP']);
    RosterFixtures::live($boss, [$asks], '2027-01-19 09:00', '2027-01-19 15:00');
    Journey::press('POST', wp11js_week($asks)['shifts'][0]['requestSwapUrl'], ['kind' => 'swap', 'to_doctor_id' => $named->id, 'note' => 'A wedding']);

    return [$asks, $named, $boss];
}

it('closes the question when the colleague it was put to leaves, and the seat can be offered to another one at once', function (): void {
    [$asks, $named] = wp11js_asked();
    $other = Journey::doctor('Other Doctor', ['DUT']);

    wp11js_set($named, 'mark_left');

    // Nobody waits for the answer of somebody who is gone.
    $request = DutyShiftSwapRequest::query()->sole();
    expect([$request->status, $request->decided_reason])->toBe(['closed', 'doctor left'])
        ->and(Journey::told($asks))->toContain('doctor.shift_swap_closed');
    Journey::asStaff($this->ops);
    expect(Journey::open('/admin/roster?week=2027-01-18&tab=swap_requests', 'admin/roster/index')['swapRequests'])->toBe([]);
    $own = wp11js_week($asks);
    expect($own['shifts'][0]['requestSwapUrl'])->not->toBeNull()
        ->and(array_column($own['colleagues'], 'doctorId'))->toBe([$other->id]);
    Journey::press('POST', $own['shifts'][0]['requestSwapUrl'], ['kind' => 'swap', 'to_doctor_id' => $other->id, 'note' => null]);
    expect(wp11js_week($other)['swapAsks'])->toHaveCount(1);
});

it('gives no seat to a colleague who said yes and was suspended before the decision', function (): void {
    [$asks, $named, $boss] = wp11js_asked();
    $question = wp11js_week($named)['swapAsks'][0];
    Journey::press('POST', $question['answerUrl'], ['answer' => 'accept', 'version' => $question['version']]);

    wp11js_set($named, 'suspend');

    Journey::asStaff($this->ops);
    $row = Journey::open('/admin/roster?week=2027-01-18&tab=swap_requests', 'admin/roster/index')['swapRequests'][0];
    Journey::refused('not_approved', 'POST', $row['decideUrl'], ['decision' => 'approve', 'reason' => 'Fine', 'version' => $row['version']], 422);
    expect(array_column(wp11js_week($asks)['shifts'], 'supervisorName'))->toBe(['Dr. Boss Doctor'])
        ->and(DutyShiftSwapRequest::query()->sole()->status)->toBe('open');

    // The supervisor says no, and the one who asked keeps the duty and may ask again.
    $row = wp11js_week($boss)['swapDecisions'][0];
    Journey::press('POST', $row['decideUrl'], ['decision' => 'decline', 'reason' => 'Not available', 'version' => $row['version']]);
    expect(wp11js_week($asks)['shifts'][0]['requestSwapUrl'])->not->toBeNull();
});

it('gives no seat to a colleague whose registration ended after the yes', function (): void {
    [, $named] = wp11js_asked('2027-01-19');
    $question = wp11js_week($named)['swapAsks'][0];
    Journey::press('POST', $question['answerUrl'], ['answer' => 'accept', 'version' => $question['version']]);
    Journey::asStaff($this->lead);
    $paper = collect(Journey::open("/admin/doctors/{$named->id}?tab=credentials", 'admin/doctors/show')['credentials']['credentials'])->firstWhere('typeCode', 'bmdc_registration');
    Journey::press('PATCH', $paper['correctDates']['url'], ['version' => $paper['version'], 'issued_on' => '2020-01-01', 'expires_on' => '2027-01-18', 'reason' => 'Misread']);

    Journey::asStaff($this->ops);
    $row = Journey::open('/admin/roster?week=2027-01-18&tab=swap_requests', 'admin/roster/index')['swapRequests'][0];
    Journey::refused('credentials_end', 'POST', $row['decideUrl'], ['decision' => 'approve', 'reason' => 'Fine', 'version' => $row['version']], 422);
});

it('keeps a doctor off sale who comes back from a suspension after the registration ended', function (): void {
    $doctor = Journey::doctor('Late Doctor', validUntil: '2027-01-20');
    Journey::savePlan($doctor, Journey::everyDay('18:00', '19:00'));
    wp11js_set($doctor, 'suspend');
    Journey::at('2027-01-21 00:05');
    Journey::night(new ExpireCredentialsJob);

    wp11js_set($doctor, 'reinstate');

    expect($doctor->refresh()->only(['status', 'is_bookable']))->toBe(['status' => 'approved', 'is_bookable' => false])
        ->and(Journey::card($doctor))->toBeNull()
        ->and(array_filter(CalendarFixtures::starts($doctor->id), fn (string $at): bool => $at > '2027-01-21'))->toBe([]);
});

it('lets a fee offer wait through a suspension: no yes meanwhile, and the same button works afterwards', function (): void {
    $doctor = Journey::doctor('Priced Doctor');
    Journey::asDoctor($doctor);
    Journey::press('POST', Journey::open('/console/fee-offers', 'console/fee-offers/index')['actions']['propose'], ['mode' => 'video', 'fee_taka' => 800, 'note' => null]);
    wp11js_set($doctor, 'suspend');

    $yes = ['answer' => 'accept', 'applies_from' => '2027-01-20', 'reason' => 'Agreed'];
    Journey::asStaff($this->admin);
    $offer = DB::table('doctor_fee_offers')->sole();
    Journey::refused('doctor_not_approved', 'POST', "/admin/doctors/{$doctor->id}/fee-offers/{$offer->id}/answer", $yes);
    expect(DB::table('fee_schedules')->where('doctor_id', $doctor->id)->count())->toBe(0);

    wp11js_set($doctor, 'reinstate');
    Journey::asStaff($this->admin);
    Journey::press('POST', Journey::open("/admin/doctors/{$doctor->id}?tab=fees", 'admin/doctors/show')['fees']['actions']['answerOffer']['url'], $yes);
    expect(Journey::publicFees($doctor)['video'])->toBe(500);
    Journey::at('2027-01-20 00:01');
    expect(Journey::publicFees($doctor)['video'])->toBe(800);
});
