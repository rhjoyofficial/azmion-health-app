<?php

declare(strict_types=1);

use App\Core\Ui\Words;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorDocumentType;
use App\Modules\Doctors\Models\DoctorSpeciality;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\ReviewFixtures;
use Tests\Support\ReviewPages;

/*
 * The routes of the reviewers (plan-WP-11, route table, group B): each with its key, its step-up and its version, and each
 * save through the page and not only through the Action. The Actions have their own tests; here is what HTTP adds.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->reviewer = AccessFixtures::actor(['ML']);
    AccessFixtures::profile($this->reviewer, 'Reviewer One');
});

/** @return array<string, array{string, string, string, bool}> name => method, address, key, step-up; {d} {c} {f} {t} are ids */
function wp11b_routes(): array
{
    $decide = PermissionKeys::DOCTOR_APPLICATIONS_DECIDE;

    return [
        'the queue' => ['GET', '/admin/doctor-applications', $decide, false],
        'one application' => ['GET', '/admin/doctor-applications/{d}', $decide, false],
        'start review' => ['POST', '/admin/doctor-applications/{d}/start-review', $decide, false],
        'decide' => ['POST', '/admin/doctor-applications/{d}/decision', $decide, true],
        'keep longer' => ['PUT', '/admin/doctor-applications/{d}/retention', $decide, true],
        'ask a link' => ['POST', '/admin/doctors/credential-files/{f}/link', $decide, false],
        'the file' => ['GET', '/admin/doctors/credential-files/{f}', $decide, false],
        'the doctors' => ['GET', '/admin/doctors', $decide, false],
        'one doctor' => ['GET', '/admin/doctors/{d}', $decide, false],
        'the status' => ['PATCH', '/admin/doctors/{d}/status', PermissionKeys::DOCTORS_SUSPEND, true],
        'the identity' => ['PATCH', '/admin/doctors/{d}/identity', $decide, false],
        'the specialities' => ['PUT', '/admin/doctors/{d}/specialities', $decide, false],
        'the BMDC number' => ['POST', '/admin/doctors/{d}/bmdc', $decide, true],
        'the profile change' => ['POST', '/admin/doctors/{d}/profile-change/decision', $decide, false],
        'one document' => ['POST', '/admin/doctors/{d}/credentials/{c}/decision', PermissionKeys::DOCTOR_CREDENTIALS_APPROVE, true],
        'the dates of a document' => ['PATCH', '/admin/doctors/{d}/credentials/{c}/dates', PermissionKeys::DOCTOR_CREDENTIALS_APPROVE, true],
        'the document types' => ['GET', '/admin/doctor-document-types', PermissionKeys::SPECIALITIES_MANAGE, false],
        'a new type' => ['POST', '/admin/doctor-document-types', PermissionKeys::SPECIALITIES_MANAGE, true],
        'a changed type' => ['PATCH', '/admin/doctor-document-types/{t}', PermissionKeys::SPECIALITIES_MANAGE, true],
    ];
}

function wp11b_address(string $pattern, Doctor $doctor): string
{
    return strtr($pattern, [
        '{d}' => $doctor->id,
        '{c}' => (string) DoctorCredential::query()->where('doctor_id', $doctor->id)->value('id'),
        '{f}' => (string) DB::table('files')->value('id'),
        '{t}' => (string) DoctorDocumentType::query()->value('id'),
    ]);
}

it('is closed to a staff member without its key, to a doctor and to a guest', function (string $method, string $pattern, string $key): void {
    $url = wp11b_address($pattern, $doctor = ReviewFixtures::application());

    // Finance holds none of the keys of the doctors module.
    AccessFixtures::actor(['FIN']);
    $this->json($method, $url)->assertForbidden();
    expect(FactorsFixtures::user(['FIN'], kind: 'staff')->can($key))->toBeFalse();

    // The doctor, properly signed in on a device of their own: what stops them is the surface, before any key is asked.
    AccessFixtures::signIn($doctor->user);
    $this->json($method, $url)->assertForbidden()->assertJsonPath('code', 'wrong_surface');

    auth()->logout();
    $this->flushSession();
    $this->json($method, $url)->assertUnauthorized();
})->with(wp11b_routes());

it('asks for the PIN again where the plan says so, before it looks at anything', function (string $method, string $pattern, string $key, bool $stepUp): void {
    $url = wp11b_address($pattern, ReviewFixtures::application());
    AccessFixtures::actor(['ADM'], stepUp: false);

    // A page that this reader may open answers as a page and not as JSON: the word is looked for in the text.
    $answer = $this->json($method, $url);

    expect(str_contains((string) $answer->baseResponse->getContent(), 'step_up_required'))->toBe($stepUp);
})->with(wp11b_routes());

it('names each route, keeps each answer out of every cache and takes no id that is no id', function (string $method, string $pattern): void {
    $uri = ltrim(strtr($pattern, ['{d}' => '{doctor}', '{c}' => '{credential}', '{f}' => '{file}', '{t}' => '{type}']), '/');
    $route = collect(Route::getRoutes()->getRoutes())->first(fn ($route): bool => $route->uri() === $uri && in_array($method, $route->methods(), true));

    expect($route)->not->toBeNull()
        ->and($route->getName())->toStartWith('admin.doctor')
        ->and($route->gatherMiddleware())->toContain('auth-page', 'surface:admin', 'device-session', 'idle');
    if (str_contains($uri, '{')) {
        $this->json($method, '/'.preg_replace('/\{\w+\}/', 'not-an-id', $uri))->assertNotFound();
    }
})->with(wp11b_routes());

describe('an application', function (): void {
    it('is shown whole, and a draft and an erased one are not there', function (): void {
        $doctor = ReviewFixtures::application(values: ['submitted_at' => '2027-01-14 06:00:00+00']);
        $props = ReviewPages::open($this, "/admin/doctor-applications/{$doctor->id}", 'admin/doctor-applications/show');

        expect($props['status'])->toBe('applied')
            ->and($props['applicant']['fullName'])->toBe($doctor->full_name)
            ->and(array_column($props['credentials'], 'typeCode'))->toBe(['bmdc_registration', 'degree_certificate', 'nid', 'background'])
            ->and(array_column($props['credentials'], 'isRequired'))->toBe([true, true, true, true])
            ->and($props['missingDocuments'])->toBe([])
            ->and($props['isConsentCurrent'])->toBeTrue()
            ->and(array_column($props['checklist'], 'key'))->toBe(ReviewFixtures::ticks())
            ->and($props['secondApproval'])->toBeNull()
            ->and($props['retention'])->toBeNull()
            ->and($props['isOwnApplication'])->toBeFalse()
            ->and($props['actions'])->toBe([
                'startReview' => url("/admin/doctor-applications/{$doctor->id}/start-review"),
                'decide' => ['url' => url("/admin/doctor-applications/{$doctor->id}/decision"), 'stepUp' => true],
                'resetSecondStep' => null,
                'back' => url('/admin/doctor-applications'),
            ]);

        ReviewPages::visit($this, '/admin/doctor-applications/'.ReviewFixtures::application('draft')->id)->assertNotFound();
        $erased = ReviewFixtures::application('rejected');
        DB::table('doctors')->where('id', $erased->id)->update(['erased_at' => '2027-01-14 06:00:00+00']);
        ReviewPages::visit($this, "/admin/doctor-applications/{$erased->id}")->assertNotFound();
    });

    it('is taken up and approved from the page, with one line that says so', function (): void {
        $doctor = ReviewFixtures::application();
        $page = ReviewPages::open($this, "/admin/doctor-applications/{$doctor->id}", 'admin/doctor-applications/show');
        ReviewPages::send($this, 'POST', $page['actions']['startReview'], ['version' => $page['version']])->assertStatus(303)->assertRedirect("/admin/doctor-applications/{$doctor->id}");

        $page = ReviewPages::open($this, "/admin/doctor-applications/{$doctor->id}", 'admin/doctor-applications/show');
        expect($page['status'])->toBe('under_review')
            ->and($page['reviewerName'])->toBe('Reviewer One')
            ->and($page['actions']['startReview'])->toBeNull();

        ReviewPages::send($this, 'POST', $page['actions']['decide']['url'], [
            'version' => $page['version'], 'decision' => 'approve', 'reason' => null, 'checklist' => array_column($page['checklist'], 'key'),
            'credentials' => array_map(fn (array $row): array => ['id' => $row['id'], 'decision' => 'verified', 'issued_on' => $row['issuedOn'], 'expires_on' => $row['expiresOn'], 'note' => null, 'reason' => null], $page['credentials']),
        ])->assertStatus(303)->assertSessionHasNoErrors();

        $page = ReviewPages::open($this, "/admin/doctor-applications/{$doctor->id}", 'admin/doctor-applications/show');
        expect($doctor->refresh()->status)->toBe('approved')
            ->and($page['reviews'])->toHaveCount(1)
            ->and($page['reviews'][0]['reviewerName'])->toBe('Reviewer One')
            ->and(array_unique(array_column($page['reviews'][0]['checklist'], 'isTicked')))->toBe([true])
            ->and($page['actions']['decide'])->toBeNull();
    });

    it('goes back with the words on the field, and nothing that was typed is kept in the session', function (): void {
        $doctor = ReviewFixtures::application();
        $url = "/admin/doctor-applications/{$doctor->id}/decision";
        $paper = DoctorCredential::query()->where('doctor_id', $doctor->id)->where('type', 'nid')->sole();
        $typed = ['version' => ReviewFixtures::version('doctors', $doctor->id), 'decision' => 'reject', 'checklist' => [], 'reason' => null,
            'credentials' => [['id' => $paper->id, 'decision' => 'rejected', 'issued_on' => '14 May', 'expires_on' => null, 'note' => null, 'reason' => 'MARKER-REASON']]];

        ReviewPages::send($this, 'POST', $url, $typed)->assertStatus(303)->assertSessionHasErrors(['reason', 'credentials.0.issued_on']);
        expect(json_encode(session()->all(), JSON_THROW_ON_ERROR))->not->toContain('MARKER-REASON')
            ->and(session()->hasOldInput())->toBeFalse()
            ->and($doctor->refresh()->status)->toBe('applied');

        // The refusal of the Action too: a word on its field, in words a person can read.
        $typed = [...$typed, 'decision' => 'approve', 'credentials' => []];
        ReviewPages::send($this, 'POST', $url, $typed)->assertStatus(303)->assertSessionHasErrors();
        $words = session('errors')->all()[0];
        expect($words)->not->toMatch('/^[a-z_.]+$/');
    });

    it('refuses a version that is over and a field the form does not have', function (): void {
        $doctor = ReviewFixtures::application();
        $version = ReviewFixtures::version('doctors', $doctor->id);
        DB::table('doctors')->where('id', $doctor->id)->update(['bio_en' => 'changed by the applicant']);
        $input = ['decision' => 'reject', 'checklist' => [], 'credentials' => [], 'reason' => 'x'];

        $this->postJson("/admin/doctor-applications/{$doctor->id}/decision", [...$input, 'version' => $version])->assertJsonPath('code', 'stale_write');
        $this->postJson("/admin/doctor-applications/{$doctor->id}/decision", $input)->assertJsonPath('code', 'stale_write');
        $this->postJson("/admin/doctor-applications/{$doctor->id}/decision", [...$input, 'credentials' => [['id' => fake()->uuid(), 'decision' => 'verified', 'status' => 'verified']]])->assertUnprocessable();
        expect($doctor->refresh()->status)->toBe('applied');
    });

    it('shows a rejected one with its days, and saves other days', function (): void {
        $doctor = ReviewFixtures::application();
        $this->postJson("/admin/doctor-applications/{$doctor->id}/decision", ['decision' => 'reject', 'checklist' => [], 'credentials' => [], 'reason' => 'not clear',
            'version' => ReviewFixtures::version('doctors', $doctor->id)])->assertStatus(303);

        $page = ReviewPages::open($this, "/admin/doctor-applications/{$doctor->id}", 'admin/doctor-applications/show');
        expect($page['retention']['changed'])->toBeNull()
            ->and($page['retention']['save']['stepUp'])->toBeTrue()
            ->and($page['reviews'][0]['reason'])->toBe('not clear');

        ReviewPages::send($this, 'PUT', $page['retention']['save']['url'], ['version' => $page['version'], 'erase_after' => '2027-12-31', 'reapply_allowed_from' => null, 'reason' => 'a court asked'])
            ->assertStatus(303)->assertSessionHasNoErrors();
        $page = ReviewPages::open($this, "/admin/doctor-applications/{$doctor->id}", 'admin/doctor-applications/show');
        expect($page['retention']['changed'])->toBe(['by' => 'Reviewer One', 'reason' => 'a court asked'])
            // A day in Dhaka, as an instant.
            ->and($page['retention']['eraseAfter'])->toStartWith('2027-12-3');
    });

    it('tells the second reviewer who said yes first', function (): void {
        ReviewFixtures::setting('doctors.approval.second_approver', true);
        $doctor = ReviewFixtures::application(values: ['submitted_at' => '2027-01-14 06:00:00+00']);
        $url = "/admin/doctor-applications/{$doctor->id}";
        expect(ReviewPages::open($this, $url, 'admin/doctor-applications/show')['secondApproval'])->toBe(['firstApprovedBy' => null, 'isFirstApprover' => false, 'firstChoices' => []]);

        $this->postJson("{$url}/decision", ['decision' => 'approve', 'checklist' => ReviewFixtures::ticks(), 'version' => ReviewFixtures::version('doctors', $doctor->id),
            'credentials' => array_map(fn (string $id, array $choice): array => ['id' => $id, ...$choice], array_keys(ReviewFixtures::choices($doctor)), ReviewFixtures::choices($doctor))])->assertStatus(303);
        $first = ReviewPages::open($this, $url, 'admin/doctor-applications/show')['secondApproval'];
        expect([$first['firstApprovedBy'], $first['isFirstApprover']])->toBe(['Reviewer One', true])
            ->and($doctor->refresh()->status)->not->toBe('approved');

        AccessFixtures::actor(['ML']);
        $first = ReviewPages::open($this, $url, 'admin/doctor-applications/show')['secondApproval'];
        $registration = DoctorCredential::query()->where('doctor_id', $doctor->id)->where('type', 'bmdc_registration')->sole();
        expect([$first['firstApprovedBy'], $first['isFirstApprover']])->toBe(['Reviewer One', false])
            // The dates that count when this reader leaves them out.
            ->and($first['firstChoices'])->toHaveCount(4)
            ->toContain(['credentialId' => $registration->id, 'decision' => 'verified', 'issuedOn' => '2020-01-01', 'expiresOn' => '2030-12-31']);

        // The first one is no reviewer any more, so nobody has approved yet.
        DB::table('users')->where('id', DB::table('doctor_approval_reviews')->where('doctor_id', $doctor->id)->value('reviewer_id'))->update(['status' => 'closed', 'closed_at' => '2027-01-15 06:00:00+00']);
        expect(ReviewPages::open($this, $url, 'admin/doctor-applications/show')['secondApproval'])->toBe(['firstApprovedBy' => null, 'isFirstApprover' => false, 'firstChoices' => []]);
    });
});

describe('a doctor', function (): void {
    it('has the facts, the tabs of the reader and the content of the open tab alone', function (): void {
        $doctor = ReviewFixtures::doctor();
        $page = ReviewPages::open($this, "/admin/doctors/{$doctor->id}", 'admin/doctors/show');

        expect($page['tab'])->toBe('profile')
            ->and(array_column($page['tabs'], 'key'))->toBe(['profile', 'credentials', 'duty', 'history'])
            ->and($page['profile'])->not->toBeNull()
            ->and([$page['credentials'], $page['history'], $page['fees'], $page['schedule'], $page['duty']])->toBe([null, null, null, null, null])
            ->and($page['doctor']['isBookable'])->toBeTrue()
            ->and($page['status']['allowed'])->toBe(['suspend', 'hide', 'mark_left'])
            ->and($page['account'])->toBeNull();

        $page = ReviewPages::open($this, "/admin/doctors/{$doctor->id}?tab=credentials", 'admin/doctors/show');
        expect(array_column($page['credentials']['credentials'], 'status'))->toBe(['verified', 'verified', 'verified', 'verified'])
            ->and($page['profile'])->toBeNull();
        ReviewPages::visit($this, "/admin/doctors/{$doctor->id}?tab=fees")->assertNotFound();
        ReviewPages::visit($this, "/admin/doctors/{$doctor->id}?tab=anything")->assertNotFound();
        ReviewPages::visit($this, '/admin/doctors/'.ReviewFixtures::application()->id)->assertNotFound();
    });

    it('is suspended and brought back from the status card, with a reason', function (): void {
        $doctor = ReviewFixtures::doctor();
        $page = ReviewPages::open($this, "/admin/doctors/{$doctor->id}", 'admin/doctors/show');
        ReviewPages::send($this, 'PATCH', $page['status']['save']['url'], ['version' => $page['version'], 'action' => 'suspend', 'reason' => ' '])->assertSessionHasErrors('reason');
        ReviewPages::send($this, 'PATCH', $page['status']['save']['url'], ['version' => $page['version'], 'action' => 'suspend', 'reason' => 'a complaint'])->assertStatus(303)->assertSessionHasNoErrors();

        $page = ReviewPages::open($this, "/admin/doctors/{$doctor->id}", 'admin/doctors/show');
        expect($page['doctor']['status'])->toBe('suspended')
            ->and($page['status']['allowed'])->toContain('reinstate')
            ->and($page['doctor']['isBookable'])->toBeFalse();
        ReviewPages::send($this, 'PATCH', $page['status']['save']['url'], ['version' => $page['version'], 'action' => 'reinstate', 'reason' => 'solved'])->assertSessionHasNoErrors();
        expect($doctor->refresh()->status)->toBe('approved');
        $page = ReviewPages::open($this, "/admin/doctors/{$doctor->id}", 'admin/doctors/show');
        ReviewPages::send($this, 'PATCH', $page['status']['save']['url'], ['version' => $page['version'], 'action' => 'mark_left', 'reason' => 'moved abroad'])->assertStatus(303)->assertSessionHasNoErrors();
        $page = ReviewPages::open($this, "/admin/doctors/{$doctor->id}", 'admin/doctors/show');
        expect([$page['doctor']['status'], $page['status']['allowed']])->toBe(['left', []])
            ->and(ReviewPages::open($this, "/admin/doctors/{$doctor->id}?tab=credentials", 'admin/doctors/show')['credentials']['credentials'])->toBe([]);
    });

    it('gets another name, other specialities and the right number from the profile tab', function (): void {
        AccessFixtures::sampleModeOff();
        $doctor = ReviewFixtures::doctor(values: ['bmdc_number' => 'A-11111']);
        $primary = Speciality::factory()->create(['is_gp' => false]);
        ReviewFixtures::paper($doctor, 'specialist_certificate', 'verified');
        $page = ReviewPages::open($this, "/admin/doctors/{$doctor->id}?tab=profile", 'admin/doctors/show');
        $save = $page['profile']['actions'];

        ReviewPages::send($this, 'PATCH', $save['saveIdentity'], ['version' => $page['version'], 'name' => ' Dr. Salma ', 'title' => 'Prof.', 'sex' => 'female', 'reason' => 'deed poll',
            'qualifications' => [['degree' => 'MBBS', 'institute' => 'DMC', 'year' => 2010]]])->assertStatus(303)->assertSessionHasNoErrors();
        ReviewPages::send($this, 'PUT', $save['saveSpecialities'], ['version' => ReviewFixtures::version('doctors', $doctor->id), 'specialities' => [$primary->id], 'primary' => $primary->id, 'reason' => 'x'])->assertSessionHasNoErrors();
        ReviewPages::send($this, 'POST', $save['correctBmdc']['url'], ['bmdc_number' => 'A-22222', 'reason' => 'a typing error', 'version' => ReviewFixtures::version('doctors', $doctor->id)])->assertStatus(303);
        // The accepted registration still shows the number of before, and the line on the next page says so.
        expect(ReviewPages::visit($this, "/admin/doctors/{$doctor->id}?tab=profile")->json('flash.toast.message'))->toBe(Words::get('doctors_admin.toast.bmdc_saved_differs'))
            ->not->toBe(Words::get('doctors_admin.toast.bmdc_saved'));
        ReviewPages::send($this, 'POST', $save['correctBmdc']['url'], ['bmdc_number' => 'A-33333', 'reason' => 'x', 'version' => $page['version']]);
        expect($doctor->refresh()->bmdc_number)->toBe('A-22222');

        $page = ReviewPages::open($this, "/admin/doctors/{$doctor->id}?tab=profile", 'admin/doctors/show');
        expect($page['doctor']['name'])->toBe('Dr. Salma')
            ->and($page['doctor']['bmdcNumber'])->toBe('A-22222')
            ->and($page['profile']['qualifications'])->toBe([['degree' => 'MBBS', 'institute' => 'DMC', 'year' => 2010]])
            ->and(array_column($page['profile']['specialities'], 'id'))->toBe([$primary->id])
            ->and(DoctorSpeciality::query()->where('doctor_id', $doctor->id)->count())->toBe(1);
    });

    it('has a change of the public words judged on the profile tab', function (string $decision, ?string $bio): void {
        $doctor = ReviewFixtures::doctor(values: ['bio_en' => 'old', 'pending_bio_en' => 'new', 'pending_submitted_at' => '2027-01-14 06:00:00+00']);
        $page = ReviewPages::open($this, "/admin/doctors/{$doctor->id}?tab=profile", 'admin/doctors/show');
        expect($page['profile']['pendingChange']['bioEn'])->toBe('new');

        ReviewPages::send($this, 'POST', $page['profile']['pendingChange']['decideUrl'], ['version' => $page['version'], 'decision' => $decision, 'reason' => $decision === 'decline' ? 'a claim' : null])->assertSessionHasNoErrors();

        expect($doctor->refresh()->bio_en)->toBe($bio)
            ->and(ReviewPages::open($this, "/admin/doctors/{$doctor->id}?tab=profile", 'admin/doctors/show')['profile']['pendingChange'])->toBeNull();
    })->with([['accept', 'new'], ['decline', 'old']]);

    it('has a renewal judged on the documents tab, and only a waiting document has the button', function (): void {
        $doctor = ReviewFixtures::doctor();
        $paper = ReviewFixtures::paper($doctor, 'bmdc_registration', 'pending', ['expires_on' => '2032-12-31']);
        $page = ReviewPages::open($this, "/admin/doctors/{$doctor->id}?tab=credentials", 'admin/doctors/show');
        $rows = collect($page['credentials']['credentials']);
        $row = $rows->firstWhere('id', $paper->id);
        expect($rows->whereNotNull('decide'))->toHaveCount(1)->and($row['decide']['stepUp'])->toBeTrue();

        $url = $row['decide']['url'];
        // A note is for colleagues and a reason is for the doctor: the wrong box is refused, not moved (R9, H5).
        $this->postJson($url, ['version' => $row['version'], 'decision' => 'verified', 'reason' => 'x'])->assertUnprocessable();
        $this->postJson($url, ['version' => $row['version'], 'decision' => 'rejected', 'reason' => 'x', 'note' => 'y'])->assertUnprocessable();
        ReviewPages::send($this, 'POST', $url, ['version' => $row['version'], 'decision' => 'verified', 'issued_on' => null, 'expires_on' => '2032-12-31', 'note' => 'register seen', 'reason' => null])->assertSessionHasNoErrors();

        expect($paper->refresh()->status)->toBe('verified')
            ->and($doctor->refresh()->credentials_valid_until->format('Y-m-d'))->toBe('2032-12-31');
        // The document of another doctor under this doctor's address.
        $other = ReviewFixtures::paper(ReviewFixtures::doctor(), 'nid');
        $this->postJson("/admin/doctors/{$doctor->id}/credentials/{$other->id}/decision", ['version' => ReviewFixtures::version('doctor_credentials', $other->id), 'decision' => 'verified'])->assertNotFound();
    });
});

describe('the document types', function (): void {
    beforeEach(function (): void {
        AccessFixtures::actor(['ADM']);
    });

    it('are listed in order, the registration locked, and a new one can be asked for', function (): void {
        $page = ReviewPages::open($this, '/admin/doctor-document-types', 'admin/doctor-document-types/index');
        $rows = collect($page['types'])->keyBy('code');
        expect($rows['bmdc_registration']['isLocked'])->toBeTrue()
            ->and($rows->where('isLocked', true))->toHaveCount(1)
            ->and($rows['nid']['hasNumber'])->toBeFalse()
            ->and(array_column($page['types'], 'sort'))->toBe(collect($page['types'])->pluck('sort')->sort()->values()->all());

        $new = ['name_bn' => 'টিকা কার্ড', 'name_en' => 'Vaccine card', 'is_required' => false, 'required_when' => 'always', 'accepts' => ['application/pdf'], 'has_number' => false, 'has_expiry' => true, 'sort' => 90, 'is_active' => true, 'reason' => 'asked by the board'];
        ReviewPages::send($this, 'POST', $page['actions']['create']['url'], $new)->assertStatus(303)->assertSessionHasNoErrors();
        $row = collect(ReviewPages::open($this, '/admin/doctor-document-types', 'admin/doctor-document-types/index')['types'])->first(fn (array $row): bool => $row['name']['en'] === 'Vaccine card');
        expect($row['hasExpiry'])->toBeTrue();

        ReviewPages::send($this, 'PATCH', $row['save']['url'], [...$new, 'version' => $row['version'], 'is_active' => false])->assertSessionHasNoErrors();
        expect(DoctorDocumentType::query()->where('code', $row['code'])->value('is_active'))->toBeFalse();
    });

    it('never ask for the number of an NID: a word on the field, no error of the database', function (): void {
        $row = collect(ReviewPages::open($this, '/admin/doctor-document-types', 'admin/doctor-document-types/index')['types'])->firstWhere('code', 'nid');
        $this->patchJson($row['save']['url'], ['name_bn' => $row['name']['bn'], 'name_en' => $row['name']['en'], 'is_required' => true, 'required_when' => 'always', 'accepts' => $row['accepts'],
            'has_number' => true, 'has_expiry' => false, 'sort' => $row['sort'], 'is_active' => true, 'reason' => 'x', 'version' => $row['version']])
            ->assertUnprocessable()->assertJsonPath('code', 'nid_number_never')->assertJsonStructure(['errors' => ['has_number']]);
    });
});
