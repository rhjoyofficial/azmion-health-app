<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorDocumentType;
use App\Modules\Doctors\Models\DoctorQualification;
use App\Modules\Doctors\Models\DoctorSpeciality;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Doctors\Support\RequiredDocuments;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;

/*
 * An accepted document proves what the application said when it was accepted (W11-A2, review of group B, H1). When the
 * applicant changes the name, the BMDC number, a degree or a speciality afterwards, the documents that prove it wait for a
 * reviewer again, in the same save.
 */

beforeEach(function (): void {
    ApplyFixtures::boot();
});

afterEach(fn () => ApplyFixtures::forgetObjects());

/** An application that came back from the reviewer with every document accepted: two degrees, general practice. */
function wp11a2_returned(string $status = 'changes_requested'): Doctor
{
    $doctor = ApplyFixtures::applicant($status, [
        'full_name' => 'Sample Nasrin Akter', 'title' => 'Dr.', 'sex' => 'female', 'languages' => ['bn', 'en'], 'bio_bn' => null, 'bio_en' => null,
        'contact_phone' => '+8801712345678', 'bmdc_number' => 'SAMPLE-771', 'submitted_at' => '2026-01-02 06:00:00+00',
    ]);
    ApplyFixtures::speciality($doctor);
    ApplyFixtures::paper($doctor, 'bmdc_registration', 'verified', ['number' => 'SAMPLE-771']);
    ApplyFixtures::paper($doctor, 'nid', 'verified', ['issued_on' => null, 'expires_on' => null]);
    foreach (['background', 'degree_certificate', 'specialist_certificate'] as $type) {
        ApplyFixtures::paper($doctor, $type, 'verified');
    }
    foreach ([['MBBS', 'SBMC', 2010], ['FCPS', 'BCPS', 2016]] as $index => [$degree, $institute, $year]) {
        DoctorQualification::factory()->create(['doctor_id' => $doctor->id, 'degree' => $degree, 'institute' => $institute, 'year' => $year, 'sort' => $index + 1]);
    }
    ApplyFixtures::reviewed($doctor, $status === 'rejected' ? 'reject' : 'request_changes', '2026-01-10 06:00:00+00', 'Please send a better photo.');

    return $doctor->refresh();
}

/** Saves the first step as it stands, with these values in it. @param  array<string, mixed>  $values */
function wp11a2_identity(array $values): void
{
    ApplyFixtures::send('PUT', '/console/application/profile', [
        'name' => 'Sample Nasrin Akter', 'title' => 'Dr.', 'sex' => 'female', 'languages' => ['bn', 'en'], 'bio_bn' => '', 'bio_en' => '',
        'contact_phone' => '01712-345678', 'bmdc_number' => 'SAMPLE-771', ...$values,
    ])->assertStatus(303);
}

/** Saves the degrees. @param  list<array{string, string|null, int|null}>  $rows  degree, institute, year */
function wp11a2_degrees(array $rows): void
{
    ApplyFixtures::send('PUT', '/console/application/qualifications', [
        'qualifications' => array_map(fn (array $row): array => array_combine(['degree', 'institute', 'year'], $row), $rows),
    ])->assertStatus(303);
}

/** @return array<string, string> the status of each document by its type */
function wp11a2_papers(Doctor $doctor): array
{
    return DB::table('doctor_credentials')->where('doctor_id', $doctor->id)->orderBy('type')->pluck('status', 'type')->all();
}

function wp11a2_paper(Doctor $doctor, string $type): DoctorCredential
{
    return $doctor->credentials()->where('type', $type)->sole();
}

/** @return list<string> the types that wait for a reviewer */
function wp11a2_waiting(Doctor $doctor): array
{
    return array_keys(wp11a2_papers($doctor), 'pending', true);
}

/** @return array<string, string> the version of each document by its type */
function wp11a2_versions(Doctor $doctor): array
{
    return $doctor->credentials()->orderBy('type')->get()->mapWithKeys(fn (DoctorCredential $paper): array => [$paper->type => ETag::forModel($paper)])->all();
}

/** The change moved the version of the documents that wait now, and of no other one. @param  list<string>  $expected  @param  array<string, string>  $before */
function wp11a2_reset(Doctor $doctor, array $expected, array $before): void
{
    expect(ApplyFixtures::errors())->toBe([])
        ->and(wp11a2_waiting($doctor))->toEqualCanonicalizing($expected)
        ->and(array_keys(array_diff_assoc(wp11a2_versions($doctor), $before)))->toEqualCanonicalizing($expected)
        ->and(AccessFixtures::audits('doctor_credential.reset'))->toHaveCount(count($expected));
}

const WP11A2_ACCEPTED = [
    'background' => 'verified', 'bmdc_registration' => 'verified', 'degree_certificate' => 'verified', 'nid' => 'verified', 'specialist_certificate' => 'verified',
];
/** Every document carries the name. */
const WP11A2_NAME = ['background', 'bmdc_registration', 'degree_certificate', 'nid', 'specialist_certificate'];
const WP11A2_NUMBER = ['bmdc_registration', 'nid'];
/** The list of types does not say which ones prove a degree: all but the two that prove who somebody is. */
const WP11A2_DEGREES = ['background', 'degree_certificate', 'specialist_certificate'];

it('lets the documents wait again that carry a changed name or number', function (string $status, array $values, array $expected): void {
    $doctor = wp11a2_returned($status);
    $other = wp11a2_returned();
    $versions = wp11a2_versions($doctor);
    ApplyFixtures::signIn($doctor);

    wp11a2_identity($values);

    wp11a2_reset($doctor, $expected, $versions);
    // The doctor of this test has general practice only, so the specialist certificate is not asked for.
    expect(app(RequiredDocuments::class)->missingForApproval($doctor->id)->pluck('code')->all())
        ->toEqualCanonicalizing(array_values(array_diff($expected, ['specialist_certificate'])))
        ->and(wp11a2_papers($other))->toBe(WP11A2_ACCEPTED);
})->with([
    'after "more information"' => ['changes_requested'],
    'a new application after a rejection' => ['rejected'],
])->with([
    'another name' => [['name' => 'Sample Farida Begum'], WP11A2_NAME],
    'another number' => [['bmdc_number' => 'SAMPLE-772'], WP11A2_NUMBER],
    'both' => [['name' => 'Sample Farida Begum', 'bmdc_number' => 'SAMPLE-772'], WP11A2_NAME],
]);

it('lets the documents about degrees wait again when a degree is added or changed', function (array $rows): void {
    $doctor = wp11a2_returned();
    $versions = wp11a2_versions($doctor);
    ApplyFixtures::signIn($doctor);

    wp11a2_degrees($rows);

    wp11a2_reset($doctor, WP11A2_DEGREES, $versions);
})->with([
    'one more' => [[['MBBS', 'SBMC', 2010], ['FCPS', 'BCPS', 2016], ['MD', null, null]]],
    'another degree' => [[['MBBS', 'SBMC', 2010], ['MRCP', 'BCPS', 2016]]],
    'another institute' => [[['MBBS', 'DMC', 2010], ['FCPS', 'BCPS', 2016]]],
    'another year' => [[['MBBS', 'SBMC', 2011], ['FCPS', 'BCPS', 2016]]],
    'one instead of two, but another one' => [[['MD', 'SBMC', 2010]]],
]);

it('resets nothing when no degree is new', function (array $rows): void {
    $doctor = wp11a2_returned();
    $versions = wp11a2_versions($doctor);
    ApplyFixtures::signIn($doctor);

    wp11a2_degrees($rows);

    wp11a2_reset($doctor, [], $versions);
})->with([
    'the same list' => [[['MBBS', 'SBMC', 2010], ['FCPS', 'BCPS', 2016]]],
    'another order' => [[['FCPS', 'BCPS', 2016], ['MBBS', 'SBMC', 2010]]],
    'more spaces' => [[[' MBBS ', 'SBMC', 2010], ['FCPS', ' BCPS ', 2016]]],
    'one taken away' => [[['MBBS', 'SBMC', 2010]]],
    'all taken away' => [[]],
]);

it('lets the specialist certificate wait again when a speciality is claimed that it was not accepted for', function (array $before, array $after, array $expected): void {
    $doctor = wp11a2_returned();
    $all = [
        'gp' => Speciality::factory()->create(['is_gp' => true]), 'gp two' => Speciality::factory()->create(['is_gp' => true]),
        'heart' => Speciality::factory()->create(['is_gp' => false]), 'skin' => Speciality::factory()->create(['is_gp' => false]),
    ];
    DB::table('doctor_specialities')->where('doctor_id', $doctor->id)->delete();
    foreach ($before as $index => $name) {
        DoctorSpeciality::factory()->create(['doctor_id' => $doctor->id, 'speciality_id' => $all[$name]->id, 'is_primary' => $index === 0]);
    }
    $versions = wp11a2_versions($doctor);
    ApplyFixtures::signIn($doctor);

    // The first one of each list is the main one.
    $ids = array_map(fn (string $name): string => $all[$name]->id, $after);
    ApplyFixtures::send('PUT', '/console/application/specialities', ['specialities' => $ids, 'primary' => $ids[0]])->assertStatus(303);

    wp11a2_reset($doctor, $expected, $versions);
})->with([
    'one added' => [['gp'], ['gp', 'heart'], ['specialist_certificate']],
    'one in the place of another' => [['heart'], ['skin'], ['specialist_certificate']],
    'another main one' => [['heart', 'skin'], ['skin', 'heart'], ['specialist_certificate']],
    'the main one taken away, so another one is the main one' => [['heart', 'skin'], ['skin'], ['specialist_certificate']],
    'the same' => [['heart', 'skin'], ['heart', 'skin'], []],
    'another order' => [['heart', 'gp', 'skin'], ['heart', 'skin', 'gp'], []],
    'general practice added' => [['heart'], ['heart', 'gp'], []],
    'another general practice as the main one' => [['gp'], ['gp two', 'gp'], []],
    'one taken away' => [['heart', 'skin'], ['heart'], []],
    'only general practice is left' => [['heart', 'gp'], ['gp'], []],
]);

it('reads from the list of types what is asked for a speciality', function (): void {
    $doctor = wp11a2_returned();
    DoctorDocumentType::factory()->create(['code' => 'fellowship-letter', 'required_when' => DoctorDocumentType::NON_GP_SPECIALITY]);
    ApplyFixtures::paper($doctor, 'fellowship-letter', 'verified');
    ApplyFixtures::signIn($doctor);
    $id = Speciality::factory()->create(['is_gp' => false])->id;

    ApplyFixtures::send('PUT', '/console/application/specialities', ['specialities' => [$id], 'primary' => $id])->assertStatus(303);

    expect(wp11a2_waiting($doctor))->toEqualCanonicalizing(['fellowship-letter', 'specialist_certificate']);
});

it('says in the log which change it was', function (Closure $change, string $type, string $reason): void {
    $doctor = wp11a2_returned();
    ApplyFixtures::signIn($doctor);

    $change();

    $reasons = array_column(array_map(fn (object $row): array => ['id' => $row->subject_id, 'reason' => $row->reason], AccessFixtures::audits('doctor_credential.reset')), 'reason', 'id');
    expect($reasons[wp11a2_paper($doctor, $type)->id])->toBe($reason);
})->with([
    'the name' => [fn () => wp11a2_identity(['name' => 'Sample Farida Begum']), 'nid', 'changed after the acceptance: name'],
    'the name and the number, on the registration' => [
        fn () => wp11a2_identity(['name' => 'Sample Farida Begum', 'bmdc_number' => 'SAMPLE-772']), 'bmdc_registration', 'changed after the acceptance: name, BMDC number',
    ],
    'the name and the number, on a degree' => [
        fn () => wp11a2_identity(['name' => 'Sample Farida Begum', 'bmdc_number' => 'SAMPLE-772']), 'degree_certificate', 'changed after the acceptance: name',
    ],
    'the degrees' => [fn () => wp11a2_degrees([['MD', null, null]]), 'degree_certificate', 'changed after the acceptance: degrees'],
    'the specialities' => [function (): void {
        $id = Speciality::factory()->create(['is_gp' => false])->id;
        ApplyFixtures::send('PUT', '/console/application/specialities', ['specialities' => [$id], 'primary' => $id])->assertStatus(303);
    }, 'specialist_certificate', 'changed after the acceptance: specialities'],
]);

it('tells the page which accepted documents each change lets wait', function (): void {
    $doctor = wp11a2_returned();
    ApplyFixtures::paper($doctor, 'other');
    $gp = $doctor->specialities()->sole()->id;
    Speciality::factory()->create(['is_gp' => false]);
    ApplyFixtures::signIn($doctor);

    $said = ApplyFixtures::props('/console/application', 'console/application/form')['checkedAgain'];

    $ids = fn (array $types): array => $doctor->credentials()->whereIn('type', $types)->pluck('id')->all();
    expect($said['name'])->toEqualCanonicalizing($ids(WP11A2_NAME))
        ->and($said['bmdcNumber'])->toEqualCanonicalizing($ids(WP11A2_NUMBER))
        ->and($said['degrees'])->toEqualCanonicalizing($ids(WP11A2_DEGREES))
        ->and($said['specialities'])->toBe($ids(['specialist_certificate']))
        ->and($said['generalPractice'])->toBe([$gp]);
});

it('resets nothing when the name and the number stay what they are', function (array $values): void {
    $doctor = wp11a2_returned();
    $versions = wp11a2_versions($doctor);
    ApplyFixtures::signIn($doctor);

    wp11a2_identity($values);

    wp11a2_reset($doctor, [], $versions);
})->with([
    'a save without a change' => [[]],
    'more spaces in the name' => [['name' => ' Sample  Nasrin   Akter ']],
    'the number in small letters, with one more dash' => [['bmdc_number' => ' sample-7-71 ']],
    'the number with Bangla digits' => [['bmdc_number' => 'SAMPLE-৭৭১']],
    'the sex' => [['sex' => 'male']],
    'the title' => [['title' => 'Prof. Dr.']],
    'the languages' => [['languages' => ['bn', 'ar']]],
    'the bio' => [['bio_en' => 'Heart care.']],
    'the phone' => [['contact_phone' => '01812345678']],
]);

it('resets nothing for a new photo', function (): void {
    $doctor = wp11a2_returned();
    ApplyFixtures::signIn($doctor);

    ApplyFixtures::send('POST', '/console/application/photo', ['photo' => ApplyFixtures::upload(ApplyFixtures::picture())])->assertStatus(303);

    expect(ApplyFixtures::errors())->toBe([])->and(wp11a2_papers($doctor))->toBe(WP11A2_ACCEPTED);
});

it('makes a decision stale that was made on the old name', function (): void {
    $doctor = wp11a2_returned();
    ApplyFixtures::signIn($doctor);
    $opened = ['doctors' => [$doctor->id, ETag::forModel($doctor)]];
    foreach (['bmdc_registration', 'nid'] as $type) {
        $paper = wp11a2_paper($doctor, $type);
        $opened[$type] = [$paper->id, ETag::forModel($paper)];
    }

    wp11a2_identity(['name' => 'Sample Farida Begum']);

    foreach ($opened as $what => [$id, $version]) {
        $table = $what === 'doctors' ? 'doctors' : 'doctor_credentials';
        expect(fn () => DB::transaction(fn (): string => ETag::check($table, $id, $version)))->toThrow(StaleWrite::class);
    }
});

it('writes one line for each document, with no number and no name in clear', function (): void {
    $doctor = wp11a2_returned();
    ApplyFixtures::signIn($doctor);

    wp11a2_identity(['name' => 'Sample Farida Begum', 'bmdc_number' => 'SAMPLE-772']);

    $rows = AccessFixtures::audits('doctor_credential.reset');
    expect(array_map(fn (object $row): string => $row->subject_id, $rows))
        ->toEqualCanonicalizing($doctor->credentials()->pluck('id')->all())
        ->and($rows)->toHaveCount(5)
        ->and(array_unique(array_map(fn (object $row): string => $row->actor_user_id, $rows)))->toBe([$doctor->user_id])
        ->and(json_decode($rows[0]->before, true))->toBe(['status' => 'verified'])
        ->and(json_decode($rows[0]->after, true)['status'])->toBe('pending')
        ->and(AccessFixtures::audits('doctor.profile_updated'))->toHaveCount(1);
    $log = ApplyFixtures::logText('doctor_credential.reset');
    foreach (['SAMPLE-771', 'SAMPLE-772', 'SAMPLE771', 'Nasrin', 'Farida'] as $private) {
        expect($log)->not->toContain($private);
    }
    // A second save of the same values finds nothing accepted and nothing changed.
    wp11a2_identity(['name' => 'Sample Farida Begum', 'bmdc_number' => 'SAMPLE-772']);
    expect(AccessFixtures::audits('doctor_credential.reset'))->toHaveCount(5);
});

it('touches only what was accepted', function (): void {
    $doctor = ApplyFixtures::applicant('changes_requested', ['full_name' => 'Sample Nasrin Akter', 'bmdc_number' => 'SAMPLE-771']);
    ApplyFixtures::paper($doctor, 'bmdc_registration', 'rejected');
    ApplyFixtures::paper($doctor, 'nid', 'superseded');
    $waiting = ApplyFixtures::paper($doctor, 'nid');
    $version = ETag::forModel($waiting);
    ApplyFixtures::signIn($doctor);

    wp11a2_identity(['name' => 'Sample Farida Begum']);

    expect($doctor->credentials()->pluck('status')->all())->toEqualCanonicalizing(['rejected', 'superseded', 'pending'])
        ->and(ETag::forModel($waiting))->toBe($version)
        ->and(AccessFixtures::audits('doctor_credential.reset'))->toBe([]);
});

it('saves neither the name nor the reset when the number is refused', function (): void {
    $doctor = wp11a2_returned();
    ApplyFixtures::signIn($doctor);

    wp11a2_identity(['name' => 'Sample Farida Begum', 'bmdc_number' => 'A-12345']);

    expect(array_keys(ApplyFixtures::errors()))->toBe(['bmdc_number'])
        ->and($doctor->refresh()->full_name)->toBe('Sample Nasrin Akter')
        ->and(wp11a2_papers($doctor))->toBe(WP11A2_ACCEPTED);
});

it('keeps a document that a reviewer accepted once, also while it waits again', function (string $type): void {
    $doctor = wp11a2_returned();
    ApplyFixtures::signIn($doctor);
    wp11a2_identity(['name' => 'Sample Farida Begum']);
    $paper = wp11a2_paper($doctor, $type);
    $urls = array_column(ApplyFixtures::props('/console/application', 'console/application/form')['credentials'], 'removeUrl', 'typeCode');

    ApplyFixtures::send('DELETE', "/console/application/credentials/{$paper->id}")->assertNotFound();

    expect($urls[$type])->toBeNull()
        ->and($paper->refresh()->status)->toBe('pending')
        ->and(AccessFixtures::audits('doctor_credential.removed'))->toBe([]);
})->with(['bmdc_registration', 'nid']);

it('does not let a new registration stand in for the check of a changed number', function (): void {
    $doctor = wp11a2_returned();
    ApplyFixtures::signIn($doctor);

    // First the document with the other number, then the claim that fits it.
    ApplyFixtures::send('POST', '/console/application/credentials', [
        'type' => 'bmdc_registration', 'number' => 'SAMPLE-772', 'files' => [ApplyFixtures::upload(ApplyFixtures::picture())],
    ])->assertStatus(303);
    expect(ApplyFixtures::errors())->toBe([])->and($doctor->credentials()->where('status', 'verified')->count())->toBe(5);
    wp11a2_identity(['bmdc_number' => 'SAMPLE-772']);

    expect($doctor->credentials()->whereIn('type', ['bmdc_registration', 'nid'])->pluck('status')->all())->toBe(['pending', 'pending', 'pending'])
        ->and(app(RequiredDocuments::class)->missingForApproval($doctor->id)->pluck('code')->all())->toEqualCanonicalizing(['bmdc_registration', 'nid']);
});

it('can be sent again, and nothing of it is accepted by itself', function (): void {
    $doctor = wp11a2_returned();
    ApplyFixtures::signIn($doctor);
    wp11a2_identity(['name' => 'Sample Farida Begum']);

    ApplyFixtures::submit()->assertStatus(303);

    expect($doctor->refresh()->status)->toBe('applied')->and(wp11a2_waiting($doctor))->toEqualCanonicalizing(WP11A2_NAME);
});
