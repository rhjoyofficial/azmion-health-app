<?php

declare(strict_types=1);

use App\Core\Files\Jobs\ScanFileJob;
use App\Modules\Doctors\Actions\Review\DecideApplication;
use App\Modules\Doctors\Actions\Review\DecideCredential;
use App\Modules\Doctors\Models\DoctorApprovalReview;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorCredentialFile;
use App\Modules\Doctors\Support\CredentialChoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\ReviewFixtures;

/*
 * plan-WP-25 decision 25: nobody can have read a file that the scanner has not found clean, so no document is accepted on it. Asked by the
 * server at every way to accept one; the page says the same beforehand.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
    ReviewFixtures::templates('doctor.credential_renewal_verified', 'doctor.credential_renewal_rejected', 'doctor.application_changes_requested', 'doctor.approved');
    $this->reviewer = AccessFixtures::actor(['ML']);
});

/** The document gets one more file that came from outside and stands like this. */
function paperWithFile(DoctorCredential $paper, string $state, string $signaturesOf = '2027-01-15 00:00:00+00'): DoctorCredential
{
    $id = strtolower((string) Str::uuid7());
    $isLooked = $state !== 'waiting';
    DB::table('files')->insert([
        'id' => $id, 'bucket' => 'clinical-docs', 'object_key' => "doctors/{$paper->doctor_id}/{$id}", 'mime' => 'application/pdf', 'size_bytes' => 10,
        'sha256' => DB::raw("decode(md5('{$id}') || md5('{$id}'), 'hex')"), 'encryption' => 'bucket',
        'scan_state' => $state, 'scan_next_at' => $isLooked ? null : '2027-01-15 00:00:00+00',
        'scanned_at' => $isLooked ? $signaturesOf : null, 'scan_signatures' => $isLooked ? '1.5.5/27885' : null, 'scan_signatures_at' => $isLooked ? $signaturesOf : null,
        'scan_found' => in_array($state, ['refused', 'unchecked'], true) ? 'Eicar-Test-Signature' : null,
        'created_at' => '2027-01-14 06:00:00+00', 'updated_at' => '2027-01-14 06:00:00+00',
    ]);
    foreach ([$paper->file_id, $id] as $sort => $file) {
        DoctorCredentialFile::query()->where('credential_id', $paper->id)->where('file_id', $file)->exists()
            || DoctorCredentialFile::factory()->create(['credential_id' => $paper->id, 'file_id' => $file, 'sort' => $sort + 1]);
    }

    return $paper->refresh();
}

/** @param  array<string, string|null>  $choice */
function judgeScanned(DoctorCredential $paper, array $choice): void
{
    app(DecideCredential::class)->handle(test()->reviewer, $paper->doctor_id, $paper->id, CredentialChoice::from($choice),
        ReviewFixtures::version('doctor_credentials', $paper->id));
}

dataset('not clean', [
    'waits for the scanner' => ['waiting', 'credential_file_waits'],
    'refused' => ['refused', 'credential_file_stopped'],
    'not read to the end' => ['unchecked', 'credential_file_stopped'],
]);

it('accepts no document of a working doctor while one of its files is not clean, and can still refuse it', function (string $state, string $code): void {
    $paper = paperWithFile(ReviewFixtures::paper(ReviewFixtures::doctor(), 'degree_certificate'), $state);

    expect(ReviewFixtures::refusal(fn () => judgeScanned($paper, ['decision' => 'verified'])))->toBe([$code, 422])
        ->and($paper->refresh()->status)->toBe('pending');

    judgeScanned($paper, ['decision' => 'rejected', 'reason' => 'Please send it again.']);
    expect($paper->refresh()->status)->toBe('rejected');
})->with('not clean');

it('asks about the one file of a document too that has no list of pages', function (): void {
    $paper = paperWithFile(ReviewFixtures::paper(ReviewFixtures::doctor(), 'degree_certificate'), 'refused');
    $bad = DB::table('files')->where('scan_state', 'refused')->value('id');
    DoctorCredentialFile::query()->where('credential_id', $paper->id)->delete();
    DB::table('doctor_credentials')->where('id', $paper->id)->update(['file_id' => $bad]);

    expect(ReviewFixtures::refusal(fn () => judgeScanned($paper->refresh(), ['decision' => 'verified'])))->toBe(['credential_file_stopped', 422]);
});

it('accepts a document whose files are all clean', function (): void {
    $paper = paperWithFile(ReviewFixtures::paper(ReviewFixtures::doctor(), 'degree_certificate'), 'clean');

    judgeScanned($paper, ['decision' => 'verified']);

    expect($paper->refresh()->status)->toBe('verified');
});

it('lets a file be scanned again first when its last look is too long ago', function (): void {
    Queue::fake([ScanFileJob::class]);
    $paper = paperWithFile(ReviewFixtures::paper(ReviewFixtures::doctor(), 'degree_certificate'), 'clean', '2026-10-01 00:00:00+00');

    expect(ReviewFixtures::refusal(fn () => judgeScanned($paper, ['decision' => 'verified'])))->toBe(['credential_file_waits', 422]);
    Queue::assertPushed(ScanFileJob::class, 1);
});

it('approves no application on such a document, keeps no first of two approvals, and accepts none on the way back to the doctor', function (string $decision, bool $needsTwo, string $state, string $code): void {
    ReviewFixtures::setting('doctors.approval.second_approver', $needsTwo);
    $doctor = ReviewFixtures::application();
    $paper = paperWithFile(DoctorCredential::query()->where('doctor_id', $doctor->id)->orderBy('id')->firstOrFail(), $state);
    $decide = fn () => app(DecideApplication::class)->handle($this->reviewer, $doctor->id, $decision, ReviewFixtures::ticks(),
        array_map(CredentialChoice::from(...), ReviewFixtures::choices($doctor)), $decision === 'approve' ? null : 'One paper is missing.', ReviewFixtures::version('doctors', $doctor->id));

    expect(ReviewFixtures::refusal($decide))->toBe([$code, 422])
        ->and($doctor->refresh()->status)->toBe('applied')
        ->and($paper->refresh()->status)->toBe('pending')
        ->and(DoctorApprovalReview::query()->where('doctor_id', $doctor->id)->exists())->toBeFalse();
})->with(['approve alone' => ['approve', false], 'the first of two' => ['approve', true], 'ask for more' => ['request_changes', false]])->with('not clean');

it('has words for both in both languages', function (string $code): void {
    foreach (['bn', 'en'] as $locale) {
        expect(__("doctors_admin.problem.{$code}", [], $locale))->not->toContain('doctors_admin.');
    }
})->with(['credential_file_waits', 'credential_file_stopped']);
