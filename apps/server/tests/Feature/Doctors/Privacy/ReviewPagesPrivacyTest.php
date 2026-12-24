<?php

declare(strict_types=1);

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorApprovalReview;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\ReviewFixtures;
use Tests\Support\ReviewPages;
use Tests\Support\SettingsFixtures;

/*
 * The values, not the names, of the review pages (R9, `doctors-pages-privacy.md`): the database is filled with words that no
 * page would hold by chance, and each page is read as text for each reader, each time with ONE key where a page has several.
 */

const WP11B_CONTACT = '+8801799000111';

beforeEach(function (): void {
    AccessFixtures::boot();
    AccessFixtures::sampleModeOff();
    $this->colleague = AccessFixtures::staff(['ML'], 'MARKER-COLLEAGUE');
    $this->nameless = AccessFixtures::staff(['ML'], null);
});

afterEach(fn () => ReviewPages::sweep());

/** A doctor or an applicant with a marker in every private field. @param array<string, mixed> $values */
function wp11b_marked(string $status, array $values = []): Doctor
{
    $values = ['contact_phone' => WP11B_CONTACT, 'bmdc_number' => 'A-10101', ...$values];
    $doctor = in_array($status, ['approved', 'suspended', 'left'], true)
        ? ReviewFixtures::doctor(values: [...$values, 'status' => $status, 'approved_at' => '2027-01-10 06:00:00+00', 'approved_by' => test()->colleague->id])
        : ReviewFixtures::application($status, $values);
    DB::table('doctor_credentials')->where('doctor_id', $doctor->id)->where('type', 'degree_certificate')
        ->update(['status' => 'rejected', 'check_note' => 'MARKER-NOTE', 'verified_by' => test()->colleague->id, 'verified_at' => '2027-01-10 06:00:00+00']);
    ReviewPages::file(DoctorCredential::query()->where('doctor_id', $doctor->id)->where('type', 'nid')->sole());
    DoctorApprovalReview::factory()->create(['doctor_id' => $doctor->id, 'reviewer_id' => test()->colleague->id, 'decision' => 'request_changes', 'reason' => 'MARKER-REVIEW', 'decided_at' => '2027-01-09 06:00:00+00',
        'checklist' => ['0123456789abcdef' => ['text' => 'MARKER-TICK', 'is_ticked' => true]]]);

    return $doctor;
}

/** What the browser is given, the whole answer as one text without the escapes of JSON. */
function wp11b_text(string $url, array $headers = []): string
{
    $response = test()->withHeaders([...SettingsFixtures::inertia(), ...$headers])->get($url)->assertOk();
    test()->flushHeaders();

    return json_encode($response->json(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/** A reader on the staff side with exactly these keys. */
function wp11b_with(string ...$keys): User
{
    $user = AccessFixtures::actor(['FIN']);
    FactorsFixtures::permissions(array_values($keys));

    return $user;
}

/** @return list<string> every way the numbers of this doctor may be written */
function wp11b_phones(Doctor $doctor): array
{
    $signIn = (string) $doctor->user->phone_enc;

    return [WP11B_CONTACT, substr(WP11B_CONTACT, 3), $signIn, substr($signIn, 3), '*******'];
}

it('never holds a phone number, a file name or a colleague without a name as eight stars', function (string $status, Closure $url): void {
    $doctor = wp11b_marked($status);
    DoctorApprovalReview::factory()->create(['doctor_id' => $doctor->id, 'reviewer_id' => $this->nameless->id, 'checklist' => [], 'decided_at' => '2027-01-11 06:00:00+00']);
    wp11b_with(...PermissionKeys::all());

    // The account card (decision 50) is the one place for the contact phone and the masked number: it is looked at in
    // ChangeDoctorPhoneTest and taken out here. The sign-in number stands nowhere, that card included.
    $text = wp11b_text($url($doctor));
    $signIn = (string) $doctor->user->phone_enc;
    expect($text)->not->toContain($signIn)->not->toContain(substr($signIn, 3));
    $answer = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
    // The reader here has no name, so the menu shows their own masked number.
    unset($answer['props']['account'], $answer['props']['auth']['user']['name']);
    $shown = json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    expect(array_values(array_filter(wp11b_phones($doctor), fn (string $phone): bool => str_contains($shown, $phone))))->toBe([]);
    expect($shown)
        ->not->toContain('MARKER-FILE-NAME')
        ->toContain('MARKER-COLLEAGUE');
})->with([
    'AD-11' => ['under_review', fn (Doctor $d): string => "/admin/doctor-applications/{$d->id}"],
    'AD-12, history' => ['approved', fn (Doctor $d): string => "/admin/doctors/{$d->id}?tab=history"],
    'AD-12, profile' => ['approved', fn (Doctor $d): string => "/admin/doctors/{$d->id}?tab=profile"],
    'AD-12, documents' => ['approved', fn (Doctor $d): string => "/admin/doctors/{$d->id}?tab=credentials"],
]);

it('shows somebody who has an application of their own what they sent, and nothing colleagues did with it', function (string $same): void {
    $other = ReviewFixtures::application(values: ['full_name' => 'MARKER-OTHER', 'bmdc_number' => 'A 101 01', 'submitted_at' => '2027-01-08 06:00:00+00']);
    $doctor = wp11b_marked('under_review', ['submitted_at' => '2027-01-08 06:00:00+00']);
    DB::table('doctor_status_history')->insert(['id' => fake()->uuid(), 'doctor_id' => $doctor->id, 'from_status' => 'applied', 'to_status' => 'under_review', 'changed_by' => $this->colleague->id, 'reason' => 'MARKER-MOVE', 'changed_at' => '2027-01-09 06:00:00+00']);
    ReviewFixtures::setting('doctors.approval.second_approver', true);
    $reader = AccessFixtures::actor(['ML']);
    $same === 'phone' ? ReviewPages::samePerson($reader, $doctor) : AccessFixtures::profile($reader, 'Me', 'A10101');
    if ($same === 'number') {
        // The other application has the number too; it would be the reader's own as well.
        DB::table('doctors')->where('id', $other->id)->update(['bmdc_number' => 'A-20202']);
    }

    $page = ReviewPages::open($this, "/admin/doctor-applications/{$doctor->id}", 'admin/doctor-applications/show');
    expect($page['isOwnApplication'])->toBeTrue()
        ->and([$page['reviewerName'], $page['secondApproval'], $page['retention'], $page['reviews'], $page['hasNumberClash']])->toBe([null, null, null, [], false])
        ->and(array_filter(array_column($page['credentials'], 'checkNote')))->toBe([])
        ->and([$page['actions']['startReview'], $page['actions']['decide'], $page['actions']['resetSecondStep']])->toBe([null, null, null])
        ->and(json_encode($page, JSON_THROW_ON_ERROR))->not->toContain('MARKER-COLLEAGUE')->not->toContain('MARKER-NOTE')->not->toContain('MARKER-REVIEW')->not->toContain('MARKER-MOVE');

    $row = collect(ReviewPages::open($this, '/admin/doctor-applications', 'admin/doctor-applications/index')['applications']['data'])->firstWhere('name', $doctor->full_name);
    expect([$row['reviewerName'], $row['hasNumberClash']])->toBe([null, false]);
    if ($same === 'phone') {
        // The filter may not say what the row keeps back.
        expect(wp11b_text('/admin/doctor-applications?filter[numberClash]=1'))->not->toContain($doctor->full_name)->toContain('MARKER-OTHER');
    }
})->with(['phone', 'number']);

it('says that a number is taken and never by whom', function (): void {
    ReviewFixtures::doctor(values: ['full_name' => 'MARKER-OTHER', 'bmdc_number' => 'A 101 01']);
    $doctor = wp11b_marked('applied');
    AccessFixtures::actor(['ML']);

    expect(ReviewPages::open($this, "/admin/doctor-applications/{$doctor->id}", 'admin/doctor-applications/show')['hasNumberClash'])->toBeTrue()
        ->and(wp11b_text("/admin/doctor-applications/{$doctor->id}"))->not->toContain('MARKER-OTHER');
});

it('keeps the history and the names from the doctor row that is the reader\'s own', function (): void {
    $doctor = wp11b_marked('approved');
    $reader = AccessFixtures::actor(['ADM']);
    ReviewPages::samePerson($reader, $doctor);

    $page = ReviewPages::open($this, "/admin/doctors/{$doctor->id}", 'admin/doctors/show');
    expect(array_column($page['tabs'], 'key'))->not->toContain('history')
        ->and([$page['status'], $page['account'], $page['doctor']['approvedBy']])->toBe([null, null, null])
        ->and($page['profile']['actions']['correctBmdc'])->toBeNull();
    ReviewPages::visit($this, "/admin/doctors/{$doctor->id}?tab=history")->assertNotFound();
    expect(wp11b_text("/admin/doctors/{$doctor->id}?tab=credentials"))->not->toContain('MARKER-NOTE')->not->toContain('MARKER-COLLEAGUE');
    $rows = ReviewPages::open($this, "/admin/doctors/{$doctor->id}?tab=credentials", 'admin/doctors/show')['credentials']['credentials'];
    expect(array_filter(array_column($rows, 'decide')))->toBe([]);
});

it('gives each key alone its own tabs, also when another one is asked for by name', function (string $key, array $tabs, bool $approver): void {
    $doctor = wp11b_marked('approved');
    wp11b_with($key);

    $page = ReviewPages::open($this, "/admin/doctors/{$doctor->id}", 'admin/doctors/show');
    expect(array_column($page['tabs'], 'key'))->toBe($tabs)
        ->and($page['doctor']['approvedBy'])->toBe($approver ? 'MARKER-COLLEAGUE' : null)
        ->and($page['status'] !== null)->toBe($key === PermissionKeys::DOCTORS_SUSPEND);
    foreach (array_diff(['profile', 'credentials', 'fees', 'schedule', 'duty', 'history'], $tabs) as $closed) {
        ReviewPages::visit($this, "/admin/doctors/{$doctor->id}?tab={$closed}")->assertNotFound();
    }
    // The browser asks for the parts by name: it gets the open tab and nothing of the others.
    $text = wp11b_text("/admin/doctors/{$doctor->id}", ['X-Inertia-Partial-Component' => 'admin/doctors/show', 'X-Inertia-Partial-Data' => 'profile,credentials,history,status,account']);
    if (! in_array('credentials', $tabs, true)) {
        expect($text)->not->toContain('MARKER-NOTE')->not->toContain('credential-files');
    }
    if ($key !== PermissionKeys::DOCTOR_APPLICATIONS_DECIDE) {
        expect($text)->not->toContain('MARKER-REVIEW')->not->toContain('MARKER-TICK');
    }
})->with([
    [PermissionKeys::DOCTOR_APPLICATIONS_DECIDE, ['profile', 'credentials', 'history'], true],
    [PermissionKeys::DOCTOR_CREDENTIALS_APPROVE, ['credentials'], false],
    [PermissionKeys::DOCTORS_SUSPEND, ['history'], true],
    [PermissionKeys::DOCTOR_SCHEDULES_EDIT_ANY, ['schedule'], false],
    [PermissionKeys::DOCTOR_ROSTER_MANAGE, ['duty'], false],
    [PermissionKeys::PAYMENT_SETTINGS_CHANGE, ['fees'], false],
    [PermissionKeys::ROLES_MANAGE, ['duty'], true],
]);

it('names in the history only what the keys of the reader cover (R9, H4)', function (string $role, array $actions, bool $decides): void {
    $doctor = wp11b_marked('approved');
    $all = ['doctor.registered', 'doctor.application_submitted', 'doctor.status_changed', 'doctor.hidden', 'doctor.application_decided', 'doctor.application_retention_changed', 'doctor.profile_updated',
        'doctor.profile_change_decided', 'doctor.bmdc_corrected', 'doctor.phone_changed', 'doctor.duty_roles_changed', 'doctor.something_new'];
    foreach ($all as $action) {
        app(AuditLogger::class)->audit($action, $doctor, [], [], "MARKER-{$action}");
    }
    foreach ([['approved', 'suspended', 'MARKER-SUSPENDED', '2027-01-03 06:00:00+00'], ['applied', 'rejected', 'MARKER-REJECTED', '2027-01-02 06:00:00+00']] as [$from, $to, $reason, $at]) {
        DB::table('doctor_status_history')->insert(['id' => fake()->uuid(), 'doctor_id' => $doctor->id, 'from_status' => $from, 'to_status' => $to, 'changed_by' => $this->colleague->id, 'reason' => $reason, 'changed_at' => $at]);
    }
    AccessFixtures::actor([$role]);

    $tab = ReviewPages::open($this, "/admin/doctors/{$doctor->id}?tab=history&limit=100", 'admin/doctors/show')['history'];
    $text = wp11b_text("/admin/doctors/{$doctor->id}?tab=history&limit=100");
    expect(array_column($tab['audit']['data'], 'action'))->toEqualCanonicalizing($actions)
        ->and($tab['reviews'] !== null)->toBe($decides)
        ->and($text)->toContain('MARKER-SUSPENDED')->not->toContain('MARKER-doctor.something_new');
    foreach (array_diff($all, $actions) as $hidden) {
        expect($text)->not->toContain("MARKER-{$hidden}");
    }
    $decides ? expect($text)->toContain('MARKER-REJECTED')->toContain('MARKER-REVIEW') : expect($text)->not->toContain('MARKER-REJECTED')->not->toContain('MARKER-REVIEW')->not->toContain('MARKER-TICK');
})->with([
    'operations' => ['OPS', ['doctor.registered', 'doctor.application_submitted', 'doctor.status_changed', 'doctor.hidden', 'doctor.duty_roles_changed'], false],
    'the medical lead' => ['ML', ['doctor.registered', 'doctor.application_submitted', 'doctor.status_changed', 'doctor.hidden', 'doctor.application_decided', 'doctor.application_retention_changed',
        'doctor.profile_updated', 'doctor.profile_change_decided', 'doctor.bmdc_corrected', 'doctor.duty_roles_changed'], true],
    'an admin' => ['ADM', ['doctor.registered', 'doctor.application_submitted', 'doctor.status_changed', 'doctor.hidden', 'doctor.application_decided', 'doctor.application_retention_changed',
        'doctor.profile_updated', 'doctor.profile_change_decided', 'doctor.bmdc_corrected', 'doctor.phone_changed', 'doctor.duty_roles_changed'], true],
]);

it('sends no number of an NID, not even one that stands in an old row', function (): void {
    $doctor = wp11b_marked('under_review');
    AccessFixtures::actor(['ML']);
    $nid = collect(ReviewPages::open($this, "/admin/doctor-applications/{$doctor->id}", 'admin/doctor-applications/show')['credentials'])->firstWhere('typeCode', 'nid');

    expect($nid['number'])->toBeNull()
        ->and(fn () => DB::transaction(fn () => DB::table('doctor_credentials')->where('id', $nid['id'])->update(['number' => '1990123456789'])))->toThrow(QueryException::class);
});
