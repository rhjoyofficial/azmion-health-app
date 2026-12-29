<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorConsentRecord;
use App\Modules\Doctors\Models\DoctorDocumentType;
use App\Modules\Doctors\Models\DoctorQualification;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;

/*
 * DC-02 and DC-03 through their real address, against the props contract (plan-WP-11 decisions 7, 11, 15, 20, 21): the form
 * while the application can be changed, the status page otherwise.
 */

beforeEach(function (): void {
    $this->clock = ApplyFixtures::boot();
});

it('shows the form with everything that was saved', function (): void {
    $doctor = ApplyFixtures::applicant(values: ['contact_phone' => '+8801712345678', 'bio_en' => 'Twenty years in Barishal.', 'title' => 'Dr.']);
    DoctorQualification::factory()->create(['doctor_id' => $doctor->id, 'degree' => 'MBBS', 'institute' => 'SBMC', 'year' => 2010, 'sort' => 1]);
    $speciality = ApplyFixtures::speciality($doctor, isGp: false);
    ApplyFixtures::paper($doctor, 'degree_certificate');
    ApplyFixtures::signIn($doctor);

    $page = ApplyFixtures::props('/console/application', 'console/application/form');

    expect($page['status'])->toBe('draft')
        ->and($page['profile'])->toMatchArray(['fullName' => $doctor->full_name, 'title' => 'Dr.', 'languages' => ['bn', 'en'], 'bioEn' => 'Twenty years in Barishal.', 'contactPhone' => '+8801712345678', 'bmdcNumber' => $doctor->bmdc_number])
        ->and($page['qualifications'])->toBe([['degree' => 'MBBS', 'institute' => 'SBMC', 'year' => 2010]])
        ->and($page['specialities'])->toBe([['id' => $speciality->id, 'name' => ['bn' => $speciality->name_bn, 'en' => $speciality->name_en], 'isPrimary' => true]])
        ->and(array_column($page['credentials'], 'typeCode'))->toBe(['degree_certificate'])
        ->and(array_column($page['missingDocuments'], 'typeCode'))->toBe(['bmdc_registration', 'nid', 'specialist_certificate', 'background'])
        ->and($page['consent']['version'])->toBe(1)
        ->and($page['consent']['isDraft'])->toBeTrue()
        ->and($page['consent']['body'])->not->toBe([])
        ->and($page['choices']['sexes'])->toBe(['female', 'male', 'other'])
        ->and(array_column($page['choices']['specialities'], 'id'))->toContain($speciality->id)
        ->and($page['limits'])->toBe(['maxSpecialities' => 3, 'maxQualifications' => 12, 'maxCredentials' => 20, 'bioMaxChars' => 2000,
            'upload' => ['maxPictures' => 4, 'pictureMaxMb' => 50, 'pdfMaxMb' => 10, 'pdfMaxPages' => 30]])
        ->and($page['actions']['submit'])->toEndWith('/console/application/submit')
        ->and($page['actions']['withdraw'])->toEndWith('/console/application/withdraw');
});

it('offers each document type as the admin set it, and never asks for the number of an NID', function (): void {
    DoctorDocumentType::query()->where('code', 'other')->sole()->update(['is_active' => false]);
    $doctor = ApplyFixtures::applicant();
    ApplyFixtures::speciality($doctor);
    ApplyFixtures::signIn($doctor);

    $types = array_column(ApplyFixtures::props('/console/application', 'console/application/form')['documentTypes'], null, 'code');

    expect(array_keys($types))->toBe(['bmdc_registration', 'degree_certificate', 'nid', 'specialist_certificate', 'background'])
        ->and($types['bmdc_registration']['hasNumber'])->toBeTrue()
        ->and($types['nid']['hasNumber'])->toBeFalse()
        ->and($types['specialist_certificate']['isRequired'])->toBeFalse()
        ->and($types['background']['isRequired'])->toBeTrue();
});

it('gives the text of the consent in the language of the page', function (): void {
    ApplyFixtures::signIn(ApplyFixtures::applicant());
    foreach (['en', 'bn'] as $locale) {
        $this->withUnencryptedCookie('locale', $locale);
        $title = ApplyFixtures::props('/console/application', 'console/application/form')['consent']['title'];

        expect($title)->toBe(DB::table('consent_documents')->where('key', 'doctor_onboarding')->where('locale', $locale)->value('title'));
    }
});

it('says when an untouched draft is erased, and a save moves that day', function (): void {
    $doctor = ApplyFixtures::applicant();
    Doctor::query()->whereKey($doctor->id)->update(['updated_at' => '2027-01-15 06:00:00+00']);
    ApplyFixtures::signIn($doctor);
    expect(ApplyFixtures::props('/console/application', 'console/application/form')['eraseOn'])->toBe('2027-02-14');

    // Eleven in the evening in Dhaka is still the 20th; the day is a Dhaka day.
    $this->clock->set(CarbonImmutable::parse('2027-01-20 19:00:00', 'UTC'));
    ApplyFixtures::signIn($doctor);
    ApplyFixtures::send('PUT', '/console/application/qualifications', ['qualifications' => [['degree' => 'MBBS', 'institute' => null, 'year' => null]]])->assertStatus(303);

    expect(ApplyFixtures::props('/console/application', 'console/application/form')['eraseOn'])->toBe('2027-02-20');
});

it('shows a waiting application without any decision, also after the first yes of two', function (string $status): void {
    $doctor = ApplyFixtures::applicant($status, ['approved_at' => '2027-01-14 06:00:00+00']);
    ApplyFixtures::reviewed($doctor, 'approve', '2027-01-14 06:00:00+00', 'FIRST-YES-WORDS');
    ApplyFixtures::signIn($doctor);

    $page = ApplyFixtures::props('/console/application', 'console/application/status');

    expect($page['status'])->toBe($status)
        ->and($page['submittedAt'])->not->toBeNull()
        ->and([$page['decidedAt'], $page['rejectedReason'], $page['reapplyFrom']])->toBe([null, null, null])
        ->and($page['actions']['start'])->toBeNull()
        ->and(json_encode($page))->not->toContain('FIRST-YES-WORDS');
})->with(['applied', 'under_review']);

it('shows a rejected doctor the reason and the day to apply again, then the form', function (): void {
    $doctor = ApplyFixtures::applicant('rejected');
    ApplyFixtures::reviewed($doctor, 'reject', '2027-01-10 06:00:00+00', 'The certificate cannot be read.');
    ApplyFixtures::signIn($doctor);

    $page = ApplyFixtures::props('/console/application', 'console/application/status');
    expect($page['rejectedReason'])->toBe('The certificate cannot be read.')
        ->and($page['decidedAt'])->toBe('2027-01-10T06:00:00Z')
        ->and($page['reapplyFrom'])->toBe('2027-02-09T06:00:00Z');

    $this->clock->set(CarbonImmutable::parse('2027-02-09 05:59:59', 'UTC'));
    ApplyFixtures::signIn($doctor);
    ApplyFixtures::props('/console/application', 'console/application/status');
    $this->clock->set(CarbonImmutable::parse('2027-02-09 06:00:00', 'UTC'));
    ApplyFixtures::signIn($doctor);
    $form = ApplyFixtures::props('/console/application', 'console/application/form');
    expect($form['reviewerMessage'])->toBe('The certificate cannot be read.')->and($form['eraseOn'])->toBeNull();
});

it('lets a reviewer open the way earlier, and the setting decides otherwise', function (): void {
    app(SettingsService::class)->asSystem()->set('doctors.reapply_after_days', 2, SettingScope::global(), 'Shorter for the test');
    $doctor = ApplyFixtures::applicant('rejected');
    ApplyFixtures::reviewed($doctor, 'reject', '2027-01-14 06:00:00+00', 'x reason');
    ApplyFixtures::signIn($doctor);
    expect(ApplyFixtures::props('/console/application', 'console/application/status')['reapplyFrom'])->toBe('2027-01-16T06:00:00Z');

    $reviewer = AccessFixtures::staff(['ML']);
    Doctor::query()->whereKey($doctor->id)->update(['reapply_allowed_from' => '2027-01-15 05:00:00+00', 'retention_override_by' => $reviewer->id, 'retention_override_reason' => 'Sent the wrong scan']);
    ApplyFixtures::props('/console/application', 'console/application/form');
});

it('stays shut when nobody wrote the rejection down', function (): void {
    $doctor = ApplyFixtures::applicant('rejected');
    ApplyFixtures::signIn($doctor);
    $this->clock->set(CarbonImmutable::parse('2029-01-15 06:00:00', 'UTC'));
    ApplyFixtures::signIn($doctor);

    expect(ApplyFixtures::props('/console/application', 'console/application/status')['reapplyFrom'])->toBeNull();
    ApplyFixtures::submit()->assertStatus(303);
    expect(ApplyFixtures::errors())->toBe(['form' => ApplyFixtures::words('application_not_open')])
        ->and($doctor->refresh()->status)->toBe('rejected');
});

it('shows an approved, a suspended and a doctor who left where they stand', function (string $status, bool $start): void {
    $doctor = ApplyFixtures::doctor($status, ['approved_at' => '2027-01-12 06:00:00+00', 'is_bookable' => false]);
    ApplyFixtures::signIn($doctor);

    $page = ApplyFixtures::props('/console/application', 'console/application/status');

    expect($page['decidedAt'])->toBe('2027-01-12T06:00:00Z')->and($page['actions']['start'] !== null)->toBe($start);
})->with([['approved', true], ['suspended', false], ['left', false]]);

it('writes no consent and no change by looking', function (): void {
    $doctor = ApplyFixtures::applicant();
    ApplyFixtures::signIn($doctor);
    $before = $doctor->refresh()->getAttributes();
    ApplyFixtures::page('/console/application')->assertOk();

    expect($doctor->refresh()->getAttributes())->toBe($before)->and(DoctorConsentRecord::query()->count())->toBe(0);
});
