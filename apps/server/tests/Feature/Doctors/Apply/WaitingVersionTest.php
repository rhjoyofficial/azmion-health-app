<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorCredentialFile;
use App\Modules\Doctors\Models\Speciality;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplyFixtures;

/*
 * What a reviewer decides is what the reviewer saw (W11-A2). A decision carries the version of the row it was made on:
 * the document (DecideCredential) or the doctor (an application, a profile change). So whatever the doctor changes there
 * has to move that version. Runs against the test buckets, every object is removed afterwards.
 */

beforeEach(function (): void {
    ApplyFixtures::boot();
});

afterEach(fn () => ApplyFixtures::forgetObjects());

/** @param  array<string, mixed>  $data */
function wp11a2_document(string $url, string $bytes, array $data = []): void
{
    ApplyFixtures::send('POST', $url, ['type' => 'degree_certificate', 'files' => [ApplyFixtures::upload($bytes)], ...$data])->assertStatus(303);
}

/** What a decision does first: is this still the version of the row? */
function wp11a2_check(string $table, string $id, ?string $version): string
{
    return DB::transaction(fn (): string => ETag::check($table, $id, $version));
}

it('makes a decision on a waiting document stale when a page came after it was opened', function (string $status, string $url): void {
    $doctor = $status === 'draft' ? ApplyFixtures::applicant() : ApplyFixtures::doctor();
    ApplyFixtures::signIn($doctor);
    wp11a2_document($url, ApplyFixtures::picture(seed: 1));
    $paper = DoctorCredential::query()->where('status', 'pending')->sole();
    $other = ApplyFixtures::paper($doctor, 'nid');
    [$opened, $untouched, $application] = [ETag::forModel($paper), ETag::forModel($other), ETag::forModel($doctor)];

    wp11a2_document($url, ApplyFixtures::picture(seed: 2), ['credential_id' => $paper->id]);

    expect(ApplyFixtures::errors())->toBe([])
        ->and(DoctorCredentialFile::query()->where('credential_id', $paper->id)->count())->toBe(2)
        ->and(ETag::forModel($paper))->not->toBe($opened)
        ->and(fn () => wp11a2_check('doctor_credentials', $paper->id, $opened))->toThrow(StaleWrite::class)
        ->and(wp11a2_check('doctor_credentials', $paper->id, ETag::forModel($paper)))->toBe(ETag::forModel($paper))
        ->and(ETag::forModel($other))->toBe($untouched)
        ->and(fn () => wp11a2_check('doctors', $doctor->id, $application))->toThrow(StaleWrite::class);
})->with([
    'in an application' => ['draft', '/console/application/credentials'],
    'after the approval' => ['approved', '/console/credentials'],
]);

it('leaves the version alone when the page is refused', function (): void {
    ApplyFixtures::signIn(ApplyFixtures::applicant());
    wp11a2_document('/console/application/credentials', ApplyFixtures::picture());
    $paper = DoctorCredential::query()->sole();
    $opened = ETag::forModel($paper);

    wp11a2_document('/console/application/credentials', ApplyFixtures::pdf(), ['credential_id' => $paper->id]);

    expect(ApplyFixtures::errors())->toBe(['files' => ApplyFixtures::words('files_mixed')])->and(ETag::forModel($paper))->toBe($opened);
});

it('makes a decision on the application or the profile stale after every other change', function (string $status, Closure $change): void {
    $doctor = $status === 'draft' ? ApplyFixtures::applicant() : ApplyFixtures::doctor();
    ApplyFixtures::complete($doctor);
    ApplyFixtures::signIn($doctor);
    $opened = ETag::forModel($doctor);

    $change($doctor);

    expect(ApplyFixtures::errors())->toBe([])
        ->and(fn () => wp11a2_check('doctors', $doctor->id, $opened))->toThrow(StaleWrite::class);
})->with([
    'the name and the number' => ['draft', fn () => ApplyFixtures::send('PUT', '/console/application/profile', [
        'name' => 'Sample Nasrin Akter', 'title' => 'Dr.', 'sex' => 'female', 'languages' => ['bn'], 'bio_bn' => '', 'bio_en' => '', 'contact_phone' => '01712-345678', 'bmdc_number' => 'SAMPLE-771',
    ])->assertStatus(303)],
    'the degrees' => ['draft', fn () => ApplyFixtures::send('PUT', '/console/application/qualifications', ['qualifications' => [['degree' => 'MBBS', 'institute' => null, 'year' => null]]])->assertStatus(303)],
    'the specialities' => ['draft', function (): void {
        $id = Speciality::factory()->create()->id;
        ApplyFixtures::send('PUT', '/console/application/specialities', ['specialities' => [$id], 'primary' => $id])->assertStatus(303);
    }],
    'the photo' => ['draft', fn () => ApplyFixtures::send('POST', '/console/application/photo', ['photo' => ApplyFixtures::upload(ApplyFixtures::picture())])->assertStatus(303)],
    'a new document' => ['draft', fn () => wp11a2_document('/console/application/credentials', ApplyFixtures::pdf())],
    'a document taken out' => ['draft', fn (Doctor $doctor) => ApplyFixtures::send('DELETE', '/console/application/credentials/'.$doctor->credentials()->firstOrFail()->id)->assertStatus(303)],
    'the sending' => ['draft', fn () => ApplyFixtures::submit()->assertStatus(303)],
    'a new document after the approval' => ['approved', fn () => wp11a2_document('/console/credentials', ApplyFixtures::pdf())],
    'a text that waits' => ['approved', fn () => ApplyFixtures::send('POST', '/console/profile/change', ['bio_en' => 'The new text.'])->assertStatus(303)],
    'a photo that waits' => ['approved', fn () => ApplyFixtures::send('POST', '/console/profile/change', ['photo' => ApplyFixtures::upload(ApplyFixtures::picture())])->assertStatus(303)],
    'the own languages' => ['approved', fn () => ApplyFixtures::send('PUT', '/console/profile', ['languages' => ['ar', 'bn'], 'contact_phone' => '01812345678'])->assertStatus(303)],
]);
