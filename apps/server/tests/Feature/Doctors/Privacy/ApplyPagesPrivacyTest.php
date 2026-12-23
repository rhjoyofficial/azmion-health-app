<?php

declare(strict_types=1);

use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\SettingsFixtures;

/*
 * What the own pages of a doctor say and what they never say (plan-WP-11 R9): marker values stand in every column a page
 * could leak, and the whole answer is searched for them.
 */

beforeEach(function (): void {
    $this->clock = ApplyFixtures::boot();
    $this->text = fn (string $url): string => (string) ApplyFixtures::page($url)->assertOk()->getContent();
});

it('never shows the number of an NID, whatever the row says', function (): void {
    $doctor = ApplyFixtures::applicant();
    ApplyFixtures::paper($doctor, 'nid');
    ApplyFixtures::paper($doctor, 'bmdc_registration', values: ['number' => 'A-VISIBLE']);
    // The model is asked for a number the database would refuse.
    DoctorCredential::retrieved(function (DoctorCredential $paper): void {
        if ($paper->type === 'nid') {
            $paper->setRawAttributes([...$paper->getAttributes(), 'number' => 'NID-1990123456789'], true);
        }
    });
    ApplyFixtures::signIn($doctor);

    expect(($this->text)('/console/application'))->not->toContain('1990123456789')->toContain('A-VISIBLE');
});

it('shows a note of a reviewer only on a document that was refused', function (string $status, bool $isShown): void {
    $applicant = ApplyFixtures::applicant();
    $sent = ApplyFixtures::applicant('applied');
    $doctor = ApplyFixtures::doctor();
    foreach ([$applicant, $sent, $doctor] as $one) {
        ApplyFixtures::paper($one, 'degree_certificate', $status, ['check_note' => 'NOTE-FOR-COLLEAGUES']);
    }
    foreach ([[$applicant, '/console/application'], [$sent, '/console/application'], [$doctor, '/console/application'], [$doctor, '/console/credentials']] as [$one, $url]) {
        ApplyFixtures::signIn($one);
        expect(str_contains(($this->text)($url), 'NOTE-FOR-COLLEAGUES'))->toBe($isShown, "{$status} on {$url}");
    }
})->with([['rejected', true], ['verified', false], ['expired', false], ['superseded', false]]);

it('shows the words to the doctor and nothing else of a review', function (): void {
    $doctor = ApplyFixtures::applicant('changes_requested');
    ApplyFixtures::reviewed($doctor, 'request_changes', '2027-01-10 06:00:00+00', 'WORDS-TO-THE-DOCTOR');
    ApplyFixtures::signIn($doctor);
    $reviewer = DB::table('doctor_approval_reviews')->value('reviewer_id');

    expect(($this->text)('/console/application'))->toContain('WORDS-TO-THE-DOCTOR')->not->toContain('PRIVATE-CHECKLIST-NOTE')->not->toContain($reviewer);
});

it('shows an old review no more once the application is a fresh one', function (string $status): void {
    $doctor = ApplyFixtures::applicant($status);
    ApplyFixtures::reviewed($doctor, 'request_changes', '2027-01-10 06:00:00+00', 'WORDS-TO-THE-DOCTOR');
    ApplyFixtures::signIn($doctor);

    expect(($this->text)('/console/application'))->not->toContain('WORDS-TO-THE-DOCTOR');
})->with(['draft', 'applied', 'under_review']);

it('says that a doctor is suspended and never why', function (): void {
    $doctor = ApplyFixtures::doctor('suspended', ['approved_at' => '2027-01-02 06:00:00+00']);
    DB::table('doctor_status_history')->insert([
        'doctor_id' => $doctor->id, 'from_status' => 'approved', 'to_status' => 'suspended', 'changed_by' => AccessFixtures::staff(['ML'])->id,
        'reason' => 'SUSPENSION-REASON', 'changed_at' => '2027-01-14 06:00:00+00',
    ]);
    ApplyFixtures::signIn($doctor);

    foreach (['/console/application', '/console/credentials', '/console/profile', '/console/consent/doctor'] as $url) {
        expect(($this->text)($url))->not->toContain('SUSPENSION-REASON');
    }
});

it('never says that a reviewer made an exception, nor who did', function (): void {
    $doctor = ApplyFixtures::applicant('rejected');
    ApplyFixtures::reviewed($doctor, 'reject', '2027-01-10 06:00:00+00', 'Not readable.');
    $reviewer = AccessFixtures::staff(['ML']);
    Doctor::query()->whereKey($doctor->id)->update(['reapply_allowed_from' => '2027-01-20 06:00:00+00', 'erase_after' => '2028-01-15 06:00:00+00',
        'retention_override_by' => $reviewer->id, 'retention_override_reason' => 'EXCEPTION-REASON']);
    ApplyFixtures::signIn($doctor);

    expect(($this->text)('/console/application'))->not->toContain('EXCEPTION-REASON')->not->toContain($reviewer->id)->not->toContain('2028-01-15');
});

it('shows the number to call on the two pages that change it and nowhere else', function (): void {
    $applicant = ApplyFixtures::applicant(values: ['contact_phone' => '+8801799887766']);
    $sent = ApplyFixtures::applicant('applied', ['contact_phone' => '+8801799887766']);
    $doctor = ApplyFixtures::doctor(values: ['contact_phone' => '+8801799887766']);
    foreach ([
        [$applicant, '/console/application', true], [$sent, '/console/application', false], [$doctor, '/console/application', false],
        [$doctor, '/console/credentials', false], [$doctor, '/console/consent/doctor', false], [$doctor, '/console/profile', true],
    ] as [$one, $url, $isShown]) {
        ApplyFixtures::signIn($one);
        expect(str_contains(($this->text)($url), '1799887766'))->toBe($isShown, $url);
    }
});

it('says until when a PDF opens only while it does, and a partial reload says the same', function (): void {
    $doctor = ApplyFixtures::applicant();
    $paper = ApplyFixtures::paper($doctor);
    DB::table('files')->where('id', $paper->file_id)->update(['created_at' => '2027-01-15 06:00:00+00']);
    $file = function (array $headers = []) use ($doctor): array {
        ApplyFixtures::signIn($doctor);
        $props = $this->withHeaders([...SettingsFixtures::inertia(), ...$headers])->get('/console/application')->assertOk()->json('props');
        $this->flushHeaders();

        return array_intersect_key($props['credentials'][0]['files'][0], ['openUntil' => 1, 'link' => 1]);
    };
    $partial = ['X-Inertia-Partial-Component' => 'console/application/form', 'X-Inertia-Partial-Data' => 'credentials'];

    expect($file()['openUntil'])->toBe('2027-01-16T06:00:00Z')->and($file()['link'])->toBeString()
        ->and($file($partial)['openUntil'])->toBe('2027-01-16T06:00:00Z');
    $this->clock->set(CarbonImmutable::parse('2027-01-16 06:00:00', 'UTC'));
    expect($file())->toBe(['openUntil' => null, 'link' => null])->and($file($partial))->toBe(['openUntil' => null, 'link' => null]);
});

it('carries no id of a file and no key of the store', function (): void {
    $doctor = ApplyFixtures::applicant();
    ApplyFixtures::paper($doctor, status: 'rejected');
    DB::table('files')->update(['created_at' => '2027-01-01 06:00:00+00']);
    ApplyFixtures::signIn($doctor);

    $text = ($this->text)('/console/application');
    expect($text)->not->toContain((string) DB::table('files')->value('id'))->not->toContain('sample/credentials');
});

it('does not tell another login that a doctor exists', function (): void {
    $doctor = ApplyFixtures::applicant();
    ApplyFixtures::signIn(ApplyFixtures::applicant());

    expect(($this->text)('/console/application'))->not->toContain($doctor->full_name)->not->toContain($doctor->id);
});
