<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Jobs\PruneRejectedApplicationsJob;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Speciality;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\JourneyFixtures as Journey;
use Tests\Support\SignUpFixtures;

/*
 * A no, and what is left of the person afterwards (plan-WP-11 decision 11, 12, R8): the applicant reads why and until when,
 * the day comes, and the same person can begin again as if nothing had been.
 */

beforeEach(function (): void {
    $this->clock = Journey::boot();
    $this->lead = AccessFixtures::staff(['ML'], 'Reviewer One');
    $this->admin = AccessFixtures::staff(['ADM'], 'Admin One');
    $this->speciality = Speciality::factory()->create(['is_gp' => true]);
    Journey::price($this->speciality->id);
});

afterEach(fn () => ApplyFixtures::forgetObjects());

it('rejects an application, erases it on the day the page names, and lets the same person begin again', function (): void {
    $phone = SignUpFixtures::proven();
    SignUpFixtures::register(['name' => 'Sample Refused Person'])->assertRedirect('/console/application');
    $doctor = Doctor::query()->where('full_name', 'Sample Refused Person')->sole();
    $save = Journey::open('/console/application', 'console/application/form')['actions'];
    Journey::press('PUT', $save['saveSpecialities'], ['specialities' => [$this->speciality->id], 'primary' => $this->speciality->id]);
    foreach (array_column(Journey::open('/console/application', 'console/application/form')['missingDocuments'], 'typeCode') as $seed => $type) {
        Journey::press('POST', $save['uploadCredential'], ['type' => $type, 'files' => [ApplyFixtures::upload(ApplyFixtures::picture(seed: $seed + 1))],
            ...($type === 'bmdc_registration' ? ['number' => 'SAMPLE-90210', 'issued_on' => '2020-02-01'] : [])]);
    }
    Journey::press('POST', Journey::open('/console/fee-offers', 'console/fee-offers/index')['actions']['propose'], ['mode' => 'video', 'fee_taka' => 800, 'note' => 'I hope so']);
    $form = Journey::open('/console/application', 'console/application/form');
    ApplyFixtures::submit($form['consent']['version'])->assertStatus(303);

    // The admin sees the offer before the decision; the no takes it back.
    Journey::asStaff($this->admin);
    $answer = Journey::open("/admin/doctors/{$doctor->id}?tab=fees", 'admin/doctors/show')['fees']['actions']['answerOffer']['url'];
    Journey::asStaff($this->lead);
    $url = "/admin/doctor-applications/{$doctor->id}";
    $page = Journey::open($url, 'admin/doctor-applications/show');
    $no = ['version' => $page['version'], 'decision' => 'reject', 'reason' => 'The registration could not be found', 'checklist' => [], 'credentials' => []];
    Journey::press('POST', $page['actions']['decide']['url'], $no);
    Journey::refused('stale_write', 'POST', $page['actions']['decide']['url'], $no);
    Journey::asStaff($this->admin);
    expect($this->postJson($answer, ['answer' => 'accept', 'applies_from' => '2027-02-01', 'reason' => 'Old page'])->status())->toBeIn([404, 409]);

    Journey::asDoctor($doctor);
    $status = Journey::open('/console/application', 'console/application/status');
    expect([$status['status'], $status['rejectedReason'], $status['actions']['start']])->toBe(['rejected', 'The registration could not be found', null])
        ->and($status['reapplyFrom'])->not->toBeNull()
        ->and(json_encode($status))->not->toContain('Reviewer One')
        ->and(Journey::told($doctor))->toBe(['doctor.application_received', 'doctor.application_rejected']);
    $step = Journey::open('/console/fee-offers', 'console/fee-offers/index');
    expect([$step['threads'][0]['steps'][0]['status'], $step['actions']])->toBe(['withdrawn', ['propose' => null, 'answer' => null, 'withdraw' => null]]);
    ApplyFixtures::submit($form['consent']['version'])->assertStatus(303);
    expect(ApplyFixtures::errors())->toBe(['form' => ApplyFixtures::words('application_not_open')]);

    // The reviewer keeps it one week longer, for a reason; the page then names another day.
    Journey::asStaff($this->lead);
    $kept = Journey::open($url, 'admin/doctor-applications/show');
    $later = CarbonImmutable::parse($kept['retention']['eraseAfter'])->addWeek();
    Journey::press('PUT', $kept['retention']['save']['url'], ['version' => $kept['version'], 'reapply_allowed_from' => null, 'erase_after' => DhakaTime::date($later), 'reason' => 'A question is open']);
    $day = DhakaTime::date(CarbonImmutable::parse(Journey::open($url, 'admin/doctor-applications/show')['retention']['eraseAfter']));
    expect($day)->toBe(DhakaTime::date($later));
    $files = StoredFile::query()->where('uploaded_by', $doctor->user_id)->get();
    expect($files)->toHaveCount(4)->and($files->every(fn (StoredFile $file): bool => ApplyFixtures::objectExists($file)))->toBeTrue();

    Journey::at(CarbonImmutable::parse($day)->subDay()->format('Y-m-d').' 03:50');
    Journey::night(new PruneRejectedApplicationsJob);
    expect(DB::table('doctors')->where('id', $doctor->id)->value('erased_at'))->toBeNull();
    Journey::at("{$day} 03:50");
    Journey::night(new PruneRejectedApplicationsJob);
    Journey::night(new PruneRejectedApplicationsJob);

    // Gone for the office, for the store, and for the login.
    expect(DB::table('doctors')->where('id', $doctor->id)->value('erased_at'))->not->toBeNull()
        ->and($files->contains(fn (StoredFile $file): bool => ApplyFixtures::objectExists($file)))->toBeFalse()
        ->and(DB::table('doctor_credentials')->where('doctor_id', $doctor->id)->count())->toBe(0)
        ->and(DB::table('doctor_fee_offers')->where('doctor_id', $doctor->id)->count())->toBe(0);
    Journey::asStaff($this->lead);
    ApplyFixtures::page($url)->assertNotFound();
    expect(collect(Journey::open('/admin/doctor-applications?filter[status]=rejected', 'admin/doctor-applications/index')['applications']['data'])->pluck('name')->all())->toBe([]);
    Journey::asStaff($this->admin);
    ApplyFixtures::page("/admin/doctors/{$doctor->id}?tab=fees")->assertNotFound();

    // The same number of the same person, and the same registration: a new application, with nothing of the old one.
    auth()->logout();
    $this->flushSession();
    expect(SignUpFixtures::proven($phone))->toBe($phone);
    SignUpFixtures::register(['name' => 'Sample Refused Person'])->assertRedirect('/console/application');
    $new = Doctor::query()->where('full_name', 'Sample Refused Person')->sole();
    $fresh = Journey::open('/console/application', 'console/application/form');
    expect($new->id)->not->toBe($doctor->id)
        ->and([$fresh['status'], $fresh['reviewerMessage'], $fresh['credentials']])->toBe(['draft', null, []])
        ->and(Journey::told($new))->toBe([]);

    Journey::keepsPrivate($phone, substr($phone, 4), 'Sample Refused Person', 'I hope so', FlowsFixtures::PIN);
});
