<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Modules\Doctors\Actions\Review\DecideApplication;
use App\Modules\Doctors\Actions\Review\SaveDocumentType;
use App\Modules\Doctors\Http\Support\CredentialFileAnswer;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorDocumentType;
use App\Modules\Doctors\Support\CredentialChoice;
use App\Modules\Doctors\Support\RequiredDocuments;
use App\Modules\Foundation\SignIn\Surface;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplicationErasureFixtures as Erasing;
use Tests\Support\ApplyFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\ReviewFixtures;
use Tests\Support\SignUpFixtures;

/*
 * A link to an own document that was made BEFORE something changed (plan-WP-11 decision 14, CR-32): the setting is lowered, the
 * application is taken back, the time is raised again. And a document of a type an admin added, from the upload to the
 * approval (decision 15). The real routes, the test buckets. The rules of the window itself: CredentialFileAnswerTest.
 */

beforeEach(function (): void {
    $this->clock = ApplyFixtures::boot();
    ApplyFixtures::templates(Erasing::KEPT, Erasing::FILES_LEFT);
});

afterEach(function (): void {
    ApplyFixtures::forgetObjects();
});

/** An own PDF that was stored at noon in Dhaka on 15 January 2027. */
function wp11w12_pdf(Doctor $doctor): StoredFile
{
    $file = ApplyFixtures::stored($doctor, ObjectPath::doctorCredential($doctor->id), ApplyFixtures::pdf(), 'application/pdf');
    DB::table('files')->where('id', $file->id)->update(['created_at' => '2027-01-15 06:00:00+00']);
    ApplyFixtures::paper($doctor, 'other', values: ['file_id' => $file->id]);

    return $file->refresh();
}

function wp11w12_link(Doctor $doctor, StoredFile $file): ?string
{
    return app(CredentialFileAnswer::class)->link($doctor->user, $file);
}

function wp11w12_opened(): int
{
    return count(AccessFixtures::audits('doctor_credential.viewed'));
}

it('closes a link that was made before the hours were lowered, and opens the document again when they are raised', function (): void {
    $doctor = ApplyFixtures::applicant();
    $file = wp11w12_pdf($doctor);
    $this->clock->set(CarbonImmutable::parse('2027-01-15 08:00:00', 'UTC'));
    ApplyFixtures::signIn($doctor);
    $made = (string) wp11w12_link($doctor, $file);
    $this->get($made)->assertOk();

    SignUpFixtures::setting('doctors.own_document_open_hours', 1);
    $this->get($made)->assertNotFound();
    expect(wp11w12_link($doctor, $file))->toBeNull()->and(wp11w12_opened())->toBe(1);

    SignUpFixtures::setting('doctors.own_document_open_hours', 3);
    $this->get((string) wp11w12_link($doctor, $file))->assertOk();

    SignUpFixtures::setting('doctors.own_document_open_hours', 0);
    $this->get($made)->assertNotFound();
    expect(wp11w12_link($doctor, $file))->toBeNull()->and(wp11w12_opened())->toBe(2);
});

it('opens nothing with a link that was made before the application was taken back', function (): void {
    $doctor = ApplyFixtures::applicant();
    $file = wp11w12_pdf($doctor);
    ApplyFixtures::signIn($doctor);
    $made = (string) wp11w12_link($doctor, $file);
    $this->get($made)->assertOk();

    ApplyFixtures::send('POST', '/console/application/withdraw', ['pin' => FactorsFixtures::PIN])->assertRedirect('/console/sign-in');
    expect(Erasing::isErased($doctor))->toBeTrue();
    // Signed out: the sign-in stands before the file.
    $this->get($made)->assertRedirect();

    // Even a session of that login that outlived the erasure, or another doctor who got the address, finds nothing.
    foreach ([$doctor->refresh(), ApplyFixtures::applicant()] as $who) {
        ApplyFixtures::signIn($who);
        expect($this->get($made)->getStatusCode())->not->toBe(200);
    }
    expect(wp11w12_opened())->toBe(1);
});

it('takes a document of a type an admin added through the upload, the look of the reviewer and the approval', function (): void {
    $type = app(SaveDocumentType::class)->create(AccessFixtures::actor(['ADM']), ['name_bn' => 'বীমার কাগজ', 'name_en' => 'Indemnity cover', 'is_required' => true,
        'required_when' => 'always', 'accepts' => ['application/pdf'], 'has_number' => false, 'has_expiry' => false, 'sort' => 50, 'is_active' => true], 'asked by the insurer');
    ReviewFixtures::templates('doctor.application_approved', 'security.doctor_approved');
    $doctor = ReviewFixtures::application('draft');
    ApplyFixtures::signIn($doctor);

    ApplyFixtures::send('POST', '/console/application/credentials', ['type' => $type->code, 'files' => [ApplyFixtures::upload(ApplyFixtures::pdf(), 'cover.pdf')]])->assertStatus(303);
    $paper = DoctorCredential::query()->where('doctor_id', $doctor->id)->where('type', $type->code)->sole();
    DB::table('doctors')->where('id', $doctor->id)->update(['status' => 'under_review', 'submitted_at' => '2027-01-15 06:00:00+00']);
    expect(app(RequiredDocuments::class)->missingForApproval($doctor->id, ReviewFixtures::DOCUMENTS)->pluck('code')->all())->toBe([$type->code]);

    $reviewer = AccessFixtures::staff(['ML']);
    ApplyFixtures::signIn($reviewer, Surface::Admin);
    $url = (string) app(CredentialFileAnswer::class)->link($reviewer, StoredFile::query()->findOrFail($paper->file_id));
    $this->get($url)->assertOk();

    // A type switched off takes no new document, and those already sent stay readable.
    DoctorDocumentType::query()->whereKey($type->id)->sole()->update(['is_active' => false]);
    $this->get($url)->assertOk();
    DoctorDocumentType::query()->whereKey($type->id)->sole()->update(['is_active' => true]);
    expect(wp11w12_opened())->toBe(2)->and(Route::has(CredentialFileAnswer::STAFF_ROUTE))->toBeTrue();

    $by = AccessFixtures::actor(['ML']);
    app(DecideApplication::class)->handle($by, $doctor->id, 'approve', ReviewFixtures::ticks(),
        array_map(CredentialChoice::from(...), ReviewFixtures::choices($doctor)), null, ReviewFixtures::version('doctors', $doctor->id));
    expect($doctor->refresh()->status)->toBe('approved')->and($paper->refresh()->status)->toBe('verified');
});
