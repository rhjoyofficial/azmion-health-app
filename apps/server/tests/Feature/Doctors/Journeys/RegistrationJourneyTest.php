<?php

declare(strict_types=1);

use App\Modules\Doctors\Jobs\ExpireCredentialsJob;
use App\Modules\Doctors\Jobs\GenerateSlotsJob;
use App\Modules\Doctors\Jobs\WarnCredentialsJob;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use Carbon\CarbonImmutable;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\JourneyFixtures as Journey;

/*
 * The life of a BMDC registration after the approval (plan-WP-11 decisions 16, 17, 20, 22): renewed in time, and not renewed
 * in time. What it decides stands in other groups: the free times, the public list, the duty.
 */

beforeEach(function (): void {
    $this->clock = Journey::boot();
    $this->lead = AccessFixtures::staff(['ML'], 'Reviewer One');
    $this->ops = AccessFixtures::staff(['OPS'], 'Planner One');
});

afterEach(fn () => ApplyFixtures::forgetObjects());

/** The doctor sends a new paper of the same number, in the place of the one in force. */
function wp11js_renew(Doctor $doctor, ?string $replaces): array
{
    return ['type' => 'bmdc_registration', 'number' => $doctor->bmdc_number, 'issued_on' => '2027-01-10', 'replaces_id' => $replaces,
        'files' => [ApplyFixtures::upload(ApplyFixtures::picture())]];
}

it('renews a registration in time, and no free time and no patient is lost', function (): void {
    $doctor = Journey::doctor('Renewing Doctor', validUntil: '2027-01-30');
    Journey::savePlan($doctor, Journey::everyDay('18:00', '19:00'));
    expect(CalendarFixtures::starts($doctor->id, '2027-01-30'))->toBe(['18:00', '18:30'])
        ->and(CalendarFixtures::starts($doctor->id, '2027-01-31'))->toBe([]);
    CalendarFixtures::hold($held = CalendarFixtures::slotAt($doctor->id, '2027-01-29 18:00'));
    $promise = CalendarFixtures::promise($held);
    $before = CalendarFixtures::starts($doctor->id);

    // The warning of the morning comes once.
    Journey::at('2027-01-16 08:00');
    Journey::night(new WarnCredentialsJob);
    Journey::at('2027-01-17 08:00');
    Journey::night(new WarnCredentialsJob);
    expect(Journey::told($doctor))->toBe(['doctor.credential_due']);

    Journey::asDoctor($doctor);
    $page = Journey::open('/console/credentials', 'console/credentials/index');
    $old = collect($page['credentials'])->firstWhere('typeCode', 'bmdc_registration');
    expect([$old['isDueSoon'], $old['canRenew'], $old['expiresOn']])->toBe([true, true, '2027-01-30']);
    Journey::press('POST', $page['actions']['upload'], wp11js_renew($doctor, $old['id']));
    // The second click on the same page: the same file is the renewal that waits, no second one and no refusal.
    $second = ApplyFixtures::send('POST', $page['actions']['upload'], wp11js_renew($doctor, $old['id']));
    expect($second->getStatusCode())->toBe(303)->and(ApplyFixtures::errors())->toBe([])
        ->and(DoctorCredential::query()->where('replaces_id', $old['id'])->count())->toBe(1)
        ->and(collect(Journey::open('/console/credentials', 'console/credentials/index')['credentials'])->firstWhere('id', $old['id'])['canRenew'])->toBeFalse()
        ->and(Journey::told($this->lead))->toBe(['staff.doctor_application_waiting'])
        // Nothing changed for a patient while it waits.
        ->and(Journey::card($doctor))->not->toBeNull();

    Journey::asStaff($this->lead);
    $row = Journey::waiting('renewals', 'renewals', 'Renewing Doctor');
    expect($row['currentExpiresOn'])->toBe('2027-01-30')->and($row['daysUntilTimesLost'])->toBeLessThanOrEqual(0);
    $tab = Journey::open($row['showUrl'], 'admin/doctors/show')['credentials'];
    $new = collect($tab['credentials'])->firstWhere('status', 'pending');
    expect($new['isRenewal'])->toBeTrue()->and($new['files'][0]['link'])->not->toBeNull();
    $this->get($new['files'][0]['link'])->assertOk();
    $yes = ['version' => $new['version'], 'decision' => 'verified', 'issued_on' => '2027-01-10', 'expires_on' => '2032-01-30', 'note' => 'Register seen', 'reason' => null];
    Journey::press('POST', $new['decide']['url'], $yes);
    Journey::refused('stale_write', 'POST', $new['decide']['url'], $yes);
    $decided = collect(Journey::open($row['showUrl'], 'admin/doctors/show')['credentials']['credentials'])->firstWhere('id', $new['id']);
    expect($decided['decide'])->toBeNull();
    Journey::refused('credential_already_decided', 'POST', $new['decide']['url'], [...$yes, 'version' => $decided['version']]);
    expect(Journey::waiting('renewals', 'renewals', 'Renewing Doctor'))->toBeNull();

    // The free times go on past the old end; the ones that stood stand, and the patient keeps theirs.
    $after = CalendarFixtures::starts($doctor->id);
    $coming = array_values(array_filter($before, fn (string $at): bool => $at > '2027-01-17 08:00'));
    expect(array_values(array_diff($coming, $after)))->toBe([])
        ->and(CalendarFixtures::starts($doctor->id, '2027-01-31'))->toBe(['18:00', '18:30'])
        ->and(CalendarFixtures::promise($held))->toBe($promise)
        ->and(CalendarFixtures::state($held))->toBe(['held', 'open'])
        ->and(Journey::told($doctor))->toBe(['doctor.credential_due', 'doctor.credential_renewal_verified']);

    // The old day comes and goes: nothing happens.
    Journey::at('2027-01-31 00:05');
    Journey::night(new ExpireCredentialsJob);
    Journey::at('2027-01-31 08:00');
    Journey::night(new WarnCredentialsJob);
    expect(Journey::told($doctor))->toHaveCount(2)
        ->and(Journey::nextFree($doctor))->toBe('2027-01-31 18:00')
        ->and(AccessFixtures::audits('doctor_credential.expired'))->toBe([]);
    Journey::asDoctor($doctor);
    $papers = collect(Journey::open('/console/credentials', 'console/credentials/index')['credentials'])->where('typeCode', 'bmdc_registration');
    expect($papers->where('status', 'verified')->pluck('expiresOn')->all())->toBe(['2032-01-30'])
        ->and($papers->firstWhere('status', 'verified')['refusedReason'])->toBeNull();
    Journey::keepsPrivate('1700999888');
});

it('ends the work of a doctor whose registration ends, in every place at once, and brings it back with a new one', function (): void {
    $doctor = Journey::doctor('Ending Doctor', ['DUT'], '2027-01-20');
    $boss = Journey::doctor('Boss Doctor', ['SUP']);
    Journey::savePlan($doctor, Journey::everyDay('18:00', '19:00'));
    CalendarFixtures::hold($held = CalendarFixtures::slotAt($doctor->id, '2027-01-20 18:00'));

    // Operations cannot plan a duty beyond the end, and do not see the paper.
    Journey::asStaff($this->ops);
    $roster = Journey::open('/admin/roster?week=2027-01-18', 'admin/roster/index');
    Journey::press('POST', $roster['actions']['createShift'], ['kind' => 'instant_gp', 'speciality_id' => null, 'starts_at' => '2027-01-20 20:00', 'ends_at' => '2027-01-21 02:00', 'reason' => 'Night']);
    $shift = Journey::open('/admin/roster?week=2027-01-18', 'admin/roster/index')['shifts'][0];
    $seat = $this->postJson($shift['actions']['addMember'], ['doctor_id' => $doctor->id, 'role' => 'duty_doctor', 'reason' => 'Night', 'version' => $shift['version']]);
    expect($seat->status())->toBe(422)->and($seat->json('code'))->toBe('credentials_end');

    // 23:55 on the last day: still at work. Five past midnight: over.
    Journey::at('2027-01-20 23:55');
    Journey::night(new ExpireCredentialsJob);
    expect(Journey::card($doctor))->not->toBeNull();
    Journey::at('2027-01-21 00:05');
    Journey::night(new ExpireCredentialsJob);
    Journey::night(new ExpireCredentialsJob);
    Journey::night(new GenerateSlotsJob);

    expect(Journey::card($doctor))->toBeNull()
        ->and($doctor->refresh()->only(['status', 'is_bookable']))->toBe(['status' => 'approved', 'is_bookable' => false])
        ->and(array_filter(CalendarFixtures::starts($doctor->id), fn (string $at): bool => $at > '2027-01-21'))->toBe([])
        // The consult of last evening belongs to its patient.
        ->and(CalendarFixtures::state($held)[0])->toBe('held')
        ->and(AccessFixtures::audits('doctor_credential.expired'))->toHaveCount(1);

    // The doctor is told in the morning, once.
    Journey::at('2027-01-21 08:00');
    Journey::night(new WarnCredentialsJob);
    Journey::night(new WarnCredentialsJob);
    expect(array_count_values(Journey::told($doctor))['doctor.credential_expired'] ?? 0)->toBe(1);

    // The doctor sees why, can still open the own week, and sends a new paper.
    Journey::asDoctor($doctor);
    $page = Journey::open('/console/credentials', 'console/credentials/index');
    $ended = collect($page['credentials'])->firstWhere('typeCode', 'bmdc_registration');
    expect([$ended['status'], $ended['canRenew']])->toBe(['expired', false])
        ->and(array_column($page['missingDocuments'], 'typeCode'))->toBe(['bmdc_registration']);
    expect(Journey::open('/console/schedule', 'console/schedule/index')['plan']['blocks'])->toHaveCount(7);
    $wrong = ApplyFixtures::send('POST', $page['actions']['upload'], wp11js_renew($doctor, $ended['id']));
    expect($wrong->getStatusCode())->toBe(303)->and(ApplyFixtures::errors())->not->toBe([]);

    // The reviewer finds the doctor under "a document is missing", and the new paper under the renewals.
    Journey::asStaff($this->lead);
    expect(array_column(Journey::waiting('documents_missing', 'documentsMissing', 'Ending Doctor')['missing'], 'en'))->toHaveCount(1);
    Journey::asDoctor($doctor);
    Journey::press('POST', $page['actions']['upload'], wp11js_renew($doctor, null));
    Journey::asStaff($this->lead);
    $row = Journey::waiting('renewals', 'renewals', 'Ending Doctor');
    expect($row['currentExpiresOn'])->toBeNull();
    $new = collect(Journey::open($row['showUrl'], 'admin/doctors/show')['credentials']['credentials'])->firstWhere('status', 'pending');
    Journey::press('POST', $new['decide']['url'], ['version' => $new['version'], 'decision' => 'verified', 'issued_on' => '2027-01-10', 'expires_on' => '2032-01-20', 'note' => null, 'reason' => null]);

    expect(Journey::waiting('documents_missing', 'documentsMissing', 'Ending Doctor'))->toBeNull()
        ->and(Journey::nextFree($doctor))->toBe('2027-01-21 18:00')
        ->and($doctor->refresh()->is_bookable)->toBeTrue()
        ->and(Journey::told($doctor))->toContain('doctor.credential_renewal_verified');
    // And the duty that was refused before.
    Journey::asStaff($this->ops);
    Journey::press('POST', $roster['actions']['createShift'], ['kind' => 'instant_gp', 'speciality_id' => null, 'starts_at' => '2027-01-22 20:00', 'ends_at' => '2027-01-23 02:00', 'reason' => 'Night']);
    foreach ([[$doctor, 'duty_doctor'], [$boss, 'supervisor']] as [$who, $role]) {
        $shift = collect(Journey::open('/admin/roster?week=2027-01-18', 'admin/roster/index')['shifts'])
            ->first(fn (array $row): bool => CarbonImmutable::parse($row['shift']['startsAt'])->equalTo('2027-01-22T14:00:00Z'));
        Journey::press('POST', $shift['actions']['addMember'], ['doctor_id' => $who->id, 'role' => $role, 'reason' => 'Night', 'version' => $shift['version']]);
    }
    Journey::keepsPrivate('1700999888');
});
