<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Support\RequiredDocuments;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;

/*
 * An accepted registration and an accepted NID prove one name and one BMDC number (W11-A2, review of group B, H1). When
 * the applicant changes one of the two afterwards, both documents wait for a reviewer again, in the same save.
 */

beforeEach(function (): void {
    ApplyFixtures::boot();
});

afterEach(fn () => ApplyFixtures::forgetObjects());

/** An application that came back from the reviewer with the registration, the NID and the degree accepted. */
function wp11a2_returned(string $status = 'changes_requested'): Doctor
{
    $doctor = ApplyFixtures::applicant($status, [
        'full_name' => 'Sample Nasrin Akter', 'title' => 'Dr.', 'sex' => 'female', 'languages' => ['bn', 'en'], 'bio_bn' => null, 'bio_en' => null,
        'contact_phone' => '+8801712345678', 'bmdc_number' => 'SAMPLE-771', 'submitted_at' => '2026-01-02 06:00:00+00',
    ]);
    ApplyFixtures::speciality($doctor);
    ApplyFixtures::paper($doctor, 'bmdc_registration', 'verified', ['number' => 'SAMPLE-771']);
    ApplyFixtures::paper($doctor, 'nid', 'verified', ['issued_on' => null, 'expires_on' => null]);
    ApplyFixtures::paper($doctor, 'degree_certificate', 'verified');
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

/** @return array<string, string> the status of each document by its type */
function wp11a2_papers(Doctor $doctor): array
{
    return DB::table('doctor_credentials')->where('doctor_id', $doctor->id)->orderBy('type')->pluck('status', 'type')->all();
}

function wp11a2_paper(Doctor $doctor, string $type): DoctorCredential
{
    return $doctor->credentials()->where('type', $type)->sole();
}

const WP11A2_ACCEPTED = ['bmdc_registration' => 'verified', 'degree_certificate' => 'verified', 'nid' => 'verified'];
const WP11A2_WAITING = ['bmdc_registration' => 'pending', 'degree_certificate' => 'verified', 'nid' => 'pending'];

it('lets the registration and the NID wait again when the name or the number changes', function (string $status, array $values): void {
    $doctor = wp11a2_returned($status);
    $other = wp11a2_returned();
    ApplyFixtures::signIn($doctor);

    wp11a2_identity($values);

    expect(ApplyFixtures::errors())->toBe([])
        ->and(wp11a2_papers($doctor))->toBe(WP11A2_WAITING)
        ->and(app(RequiredDocuments::class)->missingForApproval($doctor->id)->pluck('code')->all())->toEqualCanonicalizing(['bmdc_registration', 'nid'])
        ->and(wp11a2_papers($other))->toBe(WP11A2_ACCEPTED);
})->with([
    'after "more information"' => ['changes_requested'],
    'a new application after a rejection' => ['rejected'],
])->with([
    'another name' => [['name' => 'Sample Farida Begum']],
    'another number' => [['bmdc_number' => 'SAMPLE-772']],
    'both' => [['name' => 'Sample Farida Begum', 'bmdc_number' => 'SAMPLE-772']],
]);

it('resets nothing when the name and the number stay what they are', function (array $values): void {
    $doctor = wp11a2_returned();
    $versions = $doctor->credentials()->orderBy('id')->get()->map(fn (DoctorCredential $paper): string => ETag::forModel($paper))->all();
    ApplyFixtures::signIn($doctor);

    wp11a2_identity($values);

    expect(ApplyFixtures::errors())->toBe([])
        ->and(wp11a2_papers($doctor))->toBe(WP11A2_ACCEPTED)
        ->and($doctor->credentials()->orderBy('id')->get()->map(fn (DoctorCredential $paper): string => ETag::forModel($paper))->all())->toBe($versions)
        ->and(AccessFixtures::audits('doctor_credential.reset'))->toBe([]);
})->with([
    'a save without a change' => [[]],
    'more spaces in the name' => [['name' => ' Sample  Nasrin   Akter ']],
    'the number in small letters, without the dash' => [['bmdc_number' => ' sample771 ']],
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
        ->toEqualCanonicalizing([wp11a2_paper($doctor, 'bmdc_registration')->id, wp11a2_paper($doctor, 'nid')->id])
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
    expect(AccessFixtures::audits('doctor_credential.reset'))->toHaveCount(2);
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
    expect(ApplyFixtures::errors())->toBe([])->and($doctor->credentials()->where('status', 'verified')->count())->toBe(3);
    wp11a2_identity(['bmdc_number' => 'SAMPLE-772']);

    expect($doctor->credentials()->whereIn('type', ['bmdc_registration', 'nid'])->pluck('status')->all())->toBe(['pending', 'pending', 'pending'])
        ->and(app(RequiredDocuments::class)->missingForApproval($doctor->id)->pluck('code')->all())->toEqualCanonicalizing(['bmdc_registration', 'nid']);
});

it('can be sent again, and nothing of it is accepted by itself', function (): void {
    $doctor = wp11a2_returned();
    ApplyFixtures::signIn($doctor);
    wp11a2_identity(['name' => 'Sample Farida Begum']);

    ApplyFixtures::submit()->assertStatus(303);

    expect($doctor->refresh()->status)->toBe('applied')->and(wp11a2_papers($doctor))->toBe(WP11A2_WAITING);
});
