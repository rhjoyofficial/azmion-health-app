<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Speciality;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\JourneyFixtures as Journey;
use Tests\Support\ScheduleFixtures;
use Tests\Support\SignUpFixtures;

/*
 * From a phone number to a free time a patient can see (plan-WP-11 decisions 5 to 21, 32 to 37): the applicant, two
 * reviewers, operations and the public list, each on their own page. Friday 15 January 2027, noon in Dhaka.
 */

beforeEach(function (): void {
    $this->clock = Journey::boot();
    $this->lead = AccessFixtures::staff(['ML'], 'Reviewer One');
    $this->admin = AccessFixtures::staff(['ADM'], 'Admin One');
    $this->ops = AccessFixtures::staff(['OPS'], 'Planner One');
    $this->speciality = Speciality::factory()->create(['is_gp' => true, 'name_en' => 'General practice']);
    Journey::price($this->speciality->id);
});

afterEach(fn () => ApplyFixtures::forgetObjects());

/** A person signs up and fills the whole form, page by page. @return array{Doctor, string} the application and the number */
function wp11js_filledForm(object $test): array
{
    $phone = SignUpFixtures::proven();
    SignUpFixtures::register(['name' => 'Sample Nasrin Akter'])->assertStatus(303)->assertRedirect('/console/application');
    $page = Journey::open('/console/application', 'console/application/form');
    $save = $page['actions'];

    Journey::press('PUT', $save['saveProfile'], ['name' => 'Sample Nasrin Akter', 'title' => 'Dr.', 'sex' => 'female', 'languages' => ['bn', 'en'],
        'bio_bn' => null, 'bio_en' => 'Family doctor.', 'contact_phone' => '01700999888', 'bmdc_number' => 'SAMPLE-90210']);
    Journey::press('PUT', $save['saveQualifications'], ['qualifications' => [['degree' => 'MBBS', 'institute' => 'Sample Medical College', 'year' => 2012]]]);
    Journey::press('PUT', $save['saveSpecialities'], ['specialities' => [$test->speciality->id], 'primary' => $test->speciality->id]);
    foreach (array_column(Journey::open('/console/application', 'console/application/form')['missingDocuments'], 'typeCode') as $seed => $type) {
        Journey::press('POST', $save['uploadCredential'], ['type' => $type, 'files' => [ApplyFixtures::upload(ApplyFixtures::picture(seed: $seed + 1))],
            ...($type === 'bmdc_registration' ? ['number' => 'SAMPLE-90210', 'issued_on' => '2020-02-01'] : [])]);
    }

    return [Doctor::query()->where('full_name', 'Sample Nasrin Akter')->sole(), $phone];
}

/** What a reviewer sends to say yes to everything on the page. @param array<string, mixed> $page @return array<string, mixed> */
function wp11js_yes(array $page): array
{
    return ['version' => $page['version'], 'decision' => 'approve', 'reason' => null, 'checklist' => array_column($page['checklist'], 'key'),
        'credentials' => array_map(fn (array $row): array => ['id' => $row['id'], 'decision' => 'verified', 'issued_on' => $row['issuedOn'],
            'expires_on' => $row['hasExpiry'] ? '2030-12-31' : null, 'note' => null, 'reason' => null],
            array_values(array_filter($page['credentials'], fn (array $row): bool => $row['status'] === 'pending')))];
}

it('takes an applicant from the phone number to the first free time a patient sees', function (): void {
    [$doctor, $phone] = wp11js_filledForm($this);

    // Before it is sent nobody of the office sees it.
    $form = Journey::open('/console/application', 'console/application/form');
    expect($form['missingDocuments'])->toBe([])->and($form['actions']['submit'])->not->toBeNull();
    Journey::asStaff($this->lead);
    expect(Journey::waiting('', 'applications', $doctor->full_name))->toBeNull();
    ApplyFixtures::page("/admin/doctor-applications/{$doctor->id}")->assertNotFound();

    // Sent twice with one press, and once more from a second window.
    Journey::asDoctor($doctor);
    $key = (string) Str::uuid();
    ApplyFixtures::submit($form['consent']['version'], key: $key)->assertStatus(303);
    ApplyFixtures::submit($form['consent']['version'], key: $key)->assertStatus(303);
    ApplyFixtures::submit($form['consent']['version'])->assertStatus(303);
    expect(ApplyFixtures::errors())->toBe(['form' => ApplyFixtures::words('application_not_open')]);
    $status = Journey::open('/console/application', 'console/application/status');
    expect($status['status'])->toBe('applied')
        ->and($status['actions']['start'])->toBeNull()
        ->and(array_unique(array_column($status['credentials'], 'status')))->toBe(['pending'])
        ->and(Journey::told($doctor))->toBe(['doctor.application_received'])
        ->and(Journey::told($this->lead))->toBe(['staff.doctor_application_waiting'])
        ->and(Journey::told($this->admin))->toBe(['staff.doctor_application_waiting'])
        ->and(Journey::told($this->ops))->toBe([])
        ->and(AccessFixtures::audits('doctor.application_submitted'))->toHaveCount(1);
    // Not a doctor yet: no hours, no shifts, not in the list.
    foreach (['/console/schedule', '/console/shifts', '/console/credentials'] as $url) {
        expect(ApplyFixtures::page($url)->getStatusCode())->toBeIn([403, 404], $url);
    }
    expect(Journey::card($doctor))->toBeNull();

    // Operations have no part in it; the reviewer takes it up.
    Journey::asStaff($this->ops);
    ApplyFixtures::page('/admin/doctor-applications')->assertForbidden();
    Journey::asStaff($this->lead);
    $row = Journey::waiting('', 'applications', $doctor->full_name);
    expect($row)->toMatchArray(['status' => 'applied', 'reviewerName' => null, 'hasNumberClash' => false]);
    $old = Journey::open($row['showUrl'], 'admin/doctor-applications/show');
    Journey::press('POST', $old['actions']['startReview'], ['version' => $old['version']]);
    Journey::refused('stale_write', 'POST', $old['actions']['startReview'], ['version' => $old['version']]);
    $page = Journey::open($row['showUrl'], 'admin/doctor-applications/show');
    expect($page['reviewerName'])->toBe('Reviewer One')
        ->and($page['missingDocuments'])->toBe([])
        ->and($page['isConsentCurrent'])->toBeTrue();
    foreach ($page['credentials'] as $paper) {
        $this->get($paper['files'][0]['link'])->assertOk();
    }

    // The yes, a second click on it, and the page of a colleague that was open since before.
    Journey::press('POST', $page['actions']['decide']['url'], wp11js_yes($page));
    Journey::refused('stale_write', 'POST', $page['actions']['decide']['url'], wp11js_yes($page));
    $now = Journey::open($row['showUrl'], 'admin/doctor-applications/show');
    expect([$now['status'], $now['actions']['decide']])->toBe(['approved', null]);
    Journey::refused('application_already_decided', 'POST', $page['actions']['decide']['url'],
        ['version' => $now['version'], 'decision' => 'reject', 'reason' => 'too late', 'checklist' => [], 'credentials' => []]);
    expect(DB::table('doctor_approval_reviews')->where('doctor_id', $doctor->id)->count())->toBe(1)
        ->and(AccessFixtures::audits('doctor.application_decided'))->toHaveCount(1)
        ->and(Journey::told($doctor))->toBe(['doctor.application_received', 'doctor.application_approved'])
        ->and(Journey::told($this->admin))->toContain('security.doctor_approved');

    // In the public list, with a fee and no free time yet.
    expect(Journey::card($doctor))->toMatchArray(['name' => 'Sample Nasrin Akter', 'bmdc_number' => 'SAMPLE-90210', 'qualification_line' => 'MBBS',
        'fee_from_taka' => 500, 'next_free_at' => null, 'modes' => []]);

    // The doctor signs in from the start, with a code and the PIN of the sign-up, and makes the week.
    auth()->logout();
    $this->flushSession();
    $this->clock->advance('1 hour');
    FlowsFixtures::webSignIn(User::query()->findOrFail($doctor->user_id), 'console');
    $status = Journey::open('/console/application', 'console/application/status');
    expect($status['status'])->toBe('approved')->and($status['actions']['start'])->not->toBeNull();
    $week = Journey::open('/console/schedule', 'console/schedule/index');
    expect($week['consentDueUrl'])->toBeNull()
        ->and($week['plan']['blocks'])->toBe([])
        ->and(array_column($week['plan']['specialities'], 'id'))->toBe([$this->speciality->id]);
    $hours = ['effective_from' => '2027-01-16', 'blocks' => [ScheduleFixtures::block(6, '18:00', '20:00'), ScheduleFixtures::block(1, '09:00', '10:00')], 'version' => $week['plan']['version']];
    expect($this->postJson($week['actions']['preview'], $hours)->assertOk()->json('timesAdded'))->toBeGreaterThan(0)
        ->and(CalendarFixtures::starts($doctor->id))->toBe([]);
    Journey::press('PUT', $week['actions']['save'], $hours);
    Journey::refused('stale_write', 'PUT', $week['actions']['save'], [...$hours, 'blocks' => []]);

    expect(CalendarFixtures::starts($doctor->id, '2027-01-16'))->toBe(['18:00', '18:30', '19:00', '19:30'])
        ->and(CalendarFixtures::starts($doctor->id, '2027-01-18'))->toBe(['09:00', '09:30'])
        ->and(CalendarFixtures::starts($doctor->id, '2027-01-17'))->toBe([])
        ->and(Journey::nextFree($doctor))->toBe('2027-01-16 18:00')
        ->and(Journey::card($doctor)['modes'])->toBe(['video', 'audio']);

    // Operations see the same week on the page of the doctor.
    Journey::asStaff($this->ops);
    $tab = Journey::open("/admin/doctors/{$doctor->id}?tab=schedule", 'admin/doctors/show');
    expect(array_column($tab['schedule']['plan']['blocks'], 'start', 'weekday'))->toBe([1 => '09:00', 6 => '18:00']);

    Journey::keepsPrivate($phone, substr($phone, 4), '1700999888', 'Sample Nasrin Akter', FlowsFixtures::PIN);
});

it('sends an application back once and approves the second round, with what was accepted in the first', function (): void {
    [$doctor] = wp11js_filledForm($this);
    $first = Journey::open('/console/application', 'console/application/form');
    ApplyFixtures::submit($first['consent']['version'])->assertStatus(303);

    Journey::asStaff($this->lead);
    $url = "/admin/doctor-applications/{$doctor->id}";
    $page = Journey::open($url, 'admin/doctor-applications/show');
    $answer = [...wp11js_yes($page), 'decision' => 'request_changes', 'reason' => 'Send the NID again, please.'];
    foreach ($answer['credentials'] as $i => $choice) {
        if (array_column($page['credentials'], 'typeCode', 'id')[$choice['id']] === 'nid') {
            $answer['credentials'][$i] = [...$choice, 'decision' => 'rejected', 'reason' => 'The picture is dark'];
        }
    }
    Journey::press('POST', $page['actions']['decide']['url'], $answer);
    expect(Journey::waiting('', 'applications', $doctor->full_name))->toBeNull();

    // The applicant reads what to do, sends the one paper and submits again.
    Journey::asDoctor($doctor);
    $form = Journey::open('/console/application', 'console/application/form');
    $papers = array_column($form['credentials'], null, 'typeCode');
    expect([$form['status'], $form['reviewerMessage'], $papers['nid']['refusedReason'], $papers['bmdc_registration']['status']])
        ->toBe(['changes_requested', 'Send the NID again, please.', 'The picture is dark', 'verified'])
        ->and(array_column($form['missingDocuments'], 'typeCode'))->toBe(['nid'])
        ->and(Journey::told($doctor))->toBe(['doctor.application_received', 'doctor.application_changes_requested']);
    Journey::press('POST', $form['actions']['uploadCredential'], ['type' => 'nid', 'files' => [ApplyFixtures::upload(ApplyFixtures::picture(seed: 9))]]);
    // Another number than the one the reviewer accepted: the registration is looked at again.
    Journey::press('PUT', $form['actions']['saveProfile'], ['name' => 'Sample Nasrin Akter', 'title' => 'Dr.', 'sex' => 'female', 'languages' => ['bn'],
        'bio_bn' => null, 'bio_en' => null, 'contact_phone' => null, 'bmdc_number' => 'SAMPLE-90211']);
    ApplyFixtures::submit($form['consent']['version'])->assertStatus(303);

    // The page of the first round decides nothing.
    Journey::asStaff($this->admin);
    Journey::refused('stale_write', 'POST', $page['actions']['decide']['url'], wp11js_yes($page));
    $again = Journey::open($url, 'admin/doctor-applications/show');
    $papers = collect($again['credentials'])->where('status', 'pending')->keyBy('typeCode');
    expect($papers->keys()->sort()->values()->all())->toBe(['bmdc_registration', 'nid'])
        ->and([$papers['bmdc_registration']['wasAccepted'], $papers['bmdc_registration']['numberMatch']])->toBe([true, 'other'])
        ->and($again['reviews'][0]['reviewerName'])->toBe('Reviewer One');
    // The paper shows another number than the claim: no yes, and the application is as it was.
    $refused = $this->postJson($again['actions']['decide']['url'], wp11js_yes($again));
    expect($refused->status())->toBe(422)->and($doctor->refresh()->status)->toBe('applied');

    // Sent back once more, the number put right, and approved by the other reviewer.
    Journey::press('POST', $again['actions']['decide']['url'], ['version' => $again['version'], 'decision' => 'request_changes', 'reason' => 'The number is not the one on the paper', 'checklist' => [], 'credentials' => []]);
    Journey::asDoctor($doctor);
    $form = Journey::open('/console/application', 'console/application/form');
    Journey::press('PUT', $form['actions']['saveProfile'], ['name' => 'Sample Nasrin Akter', 'title' => 'Dr.', 'sex' => 'female', 'languages' => ['bn'],
        'bio_bn' => null, 'bio_en' => null, 'contact_phone' => null, 'bmdc_number' => 'SAMPLE-90210']);
    ApplyFixtures::submit($form['consent']['version'])->assertStatus(303);
    Journey::asStaff($this->admin);
    $last = Journey::open($url, 'admin/doctor-applications/show');
    Journey::press('POST', $last['actions']['decide']['url'], wp11js_yes($last));

    expect($doctor->refresh()->only(['status', 'is_bookable', 'bmdc_number']))->toBe(['status' => 'approved', 'is_bookable' => true, 'bmdc_number' => 'SAMPLE-90210'])
        ->and(Journey::card($doctor))->not->toBeNull()
        ->and(Journey::told($doctor))->toBe(['doctor.application_received', 'doctor.application_changes_requested', 'doctor.application_received',
            'doctor.application_changes_requested', 'doctor.application_received', 'doctor.application_approved']);
    Journey::keepsPrivate('The picture is dark', '1700999888');
});
