<?php

declare(strict_types=1);

use App\Modules\Doctors\Actions\Review\CorrectBmdcNumber;
use App\Modules\Doctors\Actions\Review\DecideApplication;
use App\Modules\Doctors\Actions\Review\DecideCredential;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorApprovalReview;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Support\CredentialChoice;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ReviewFixtures;
use Tests\Support\ReviewPages;

/*
 * The number a doctor claims and the number on the registration that was accepted are one number (review of W11-B, H1). The
 * documents an applicant had accepted stay accepted in the next round, so the approval itself must hold the two together:
 * whatever happened before it, nobody is approved under a number that no accepted registration shows.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    ReviewFixtures::templates('doctor.application_approved', 'doctor.application_rejected', 'doctor.application_changes_requested', 'security.doctor_approved');
    $this->reviewer = AccessFixtures::actor(['ML']);
});

/** @param  array<string, array<string, string|null>>|null  $choices */
function wp11b_numberDecide(Doctor $doctor, string $decision = 'approve', ?array $choices = null): string
{
    return app(DecideApplication::class)->handle(test()->reviewer, $doctor->id, $decision, ReviewFixtures::ticks(),
        array_map(CredentialChoice::from(...), $choices ?? ReviewFixtures::choices($doctor)), $decision === 'approve' ? null : 'a better photo, please',
        ReviewFixtures::version('doctors', $doctor->id));
}

/** @return list<array{string, string|null}> status and number of every registration, oldest first */
function wp11b_registrations(Doctor $doctor): array
{
    return DoctorCredential::query()->where('doctor_id', $doctor->id)->where('type', 'bmdc_registration')->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (DoctorCredential $row): array => [$row->status, $row->number])->all();
}

function wp11b_putNumber(Doctor $doctor, ?string $number): void
{
    DB::table('doctor_credentials')->where('doctor_id', $doctor->id)->where('type', 'bmdc_registration')->update(['number' => $number]);
}

it('refuses an approval when the registration shows another number, and writes nothing', function (): void {
    $doctor = ReviewFixtures::application(values: ['bmdc_number' => 'SAMPLE-11111']);
    wp11b_putNumber($doctor, 'SAMPLE-22222');

    expect(ReviewFixtures::refusal(fn () => wp11b_numberDecide($doctor)))->toBe(['registration_number_differs', 422])
        ->and($doctor->refresh()->only(['status', 'is_bookable']))->toBe(['status' => 'applied', 'is_bookable' => false])
        ->and(DoctorApprovalReview::query()->where('doctor_id', $doctor->id)->exists())->toBeFalse()
        ->and(wp11b_registrations($doctor))->toBe([['pending', 'SAMPLE-22222']])
        ->and(ReviewFixtures::notices($doctor->user_id))->toBe([]);
});

it('takes one number in two spellings, and a registration that was sent without a number', function (?string $onPaper): void {
    $doctor = ReviewFixtures::application(values: ['bmdc_number' => 'SAMPLE-12-345']);
    wp11b_putNumber($doctor, $onPaper);

    expect(wp11b_numberDecide($doctor))->toBe('approved');
})->with(['spaces and strokes' => ['sample 12/345'], 'no dash' => ['Sample12345'], 'none' => [null]]);

it('refuses the next round when the number was changed after the registration was accepted', function (string $decision, string $status): void {
    $doctor = ReviewFixtures::application(values: ['full_name' => 'Dr. First', 'bmdc_number' => 'SAMPLE-11111', 'submitted_at' => '2027-01-14 06:00:00+00']);
    expect(wp11b_numberDecide($doctor, $decision))->toBe($status)
        ->and(wp11b_registrations($doctor))->toBe([['verified', 'SAMPLE-11111']]);
    // The applicant becomes somebody else and sends it again. Straight in the table: this rule must hold by itself, also when the
    // documents were not put back to waiting.
    $this->clock->advance('1 day');
    AccessFixtures::signIn($this->reviewer);
    DB::table('doctors')->where('id', $doctor->id)->update(['full_name' => 'Dr. Second', 'bmdc_number' => 'SAMPLE-99999', 'status' => 'applied', 'submitted_at' => '2027-01-16 06:00:00+00']);

    expect(ReviewFixtures::refusal(fn () => wp11b_numberDecide($doctor)))->toBe(['registration_number_differs', 422])
        ->and($doctor->refresh()->only(['status', 'is_bookable', 'approved_at']))->toBe(['status' => 'applied', 'is_bookable' => false, 'approved_at' => null]);

    // The number of before, and nothing stands in the way any more.
    DB::table('doctors')->where('id', $doctor->id)->update(['bmdc_number' => 'SAMPLE-11111']);
    expect(wp11b_numberDecide($doctor))->toBe('approved');
})->with([
    'after "more information"' => ['request_changes', 'changes_requested'],
    'after a rejection' => ['reject', 'rejected'],
]);

it('compares the registration that stands after the decision, not the one before it', function (string $old, string $new, bool $isApproved): void {
    $doctor = ReviewFixtures::application(values: ['bmdc_number' => 'SAMPLE-11111']);
    DoctorCredential::query()->where('doctor_id', $doctor->id)->where('type', 'bmdc_registration')->sole()
        ->update(['number' => $old, 'status' => 'verified', 'verified_by' => $this->reviewer->id, 'verified_at' => '2027-01-10 00:00:00+00']);
    $this->clock->advance('1 second');
    ReviewFixtures::paper($doctor, 'bmdc_registration', values: ['number' => $new]);

    if ($isApproved) {
        expect(wp11b_numberDecide($doctor))->toBe('approved')
            ->and(wp11b_registrations($doctor))->toBe([['superseded', $old], ['verified', $new]]);

        return;
    }
    expect(ReviewFixtures::refusal(fn () => wp11b_numberDecide($doctor)))->toBe(['registration_number_differs', 422])
        ->and(wp11b_registrations($doctor))->toBe([['verified', $old], ['pending', $new]])
        ->and($doctor->refresh()->status)->toBe('applied');
})->with([
    'the right one is replaced by another number' => ['SAMPLE-11111', 'SAMPLE-22222', false],
    'the wrong one is replaced by the right number' => ['SAMPLE-22222', 'SAMPLE-11111', true],
]);

it('lets a new registration be refused while the accepted one stands', function (): void {
    $doctor = ReviewFixtures::application(values: ['bmdc_number' => 'SAMPLE-11111']);
    DoctorCredential::query()->where('doctor_id', $doctor->id)->where('type', 'bmdc_registration')->sole()
        ->update(['status' => 'verified', 'verified_by' => $this->reviewer->id, 'verified_at' => '2027-01-10 00:00:00+00']);
    ReviewFixtures::paper($doctor, 'bmdc_registration', values: ['number' => 'SAMPLE-22222']);

    expect(wp11b_numberDecide($doctor, choices: ReviewFixtures::choices($doctor, ['bmdc_registration' => ['decision' => 'rejected', 'issued_on' => null, 'expires_on' => null, 'reason' => 'of another person']])))
        ->toBe('approved');
});

it('is asked for the first of two approvals too', function (): void {
    ReviewFixtures::setting('doctors.approval.second_approver', true);
    $doctor = ReviewFixtures::application(values: ['bmdc_number' => 'SAMPLE-11111']);
    wp11b_putNumber($doctor, 'SAMPLE-22222');

    expect(ReviewFixtures::refusal(fn () => wp11b_numberDecide($doctor)))->toBe(['registration_number_differs', 422])
        ->and(DoctorApprovalReview::query()->where('doctor_id', $doctor->id)->exists())->toBeFalse();
});

it('refuses a new registration with another number for a doctor who works here, until the number is corrected', function (): void {
    ReviewFixtures::templates('doctor.credential_renewal_verified', 'doctor.credential_renewal_rejected');
    $doctor = ReviewFixtures::doctor(values: ['bmdc_number' => 'SAMPLE-11111']);
    $this->clock->advance('1 second');
    $renewal = ReviewFixtures::paper($doctor, 'bmdc_registration', values: ['number' => 'SAMPLE-22222']);
    $accept = fn () => app(DecideCredential::class)->handle($this->reviewer, $doctor->id, $renewal->id,
        CredentialChoice::from(['decision' => 'verified', 'expires_on' => '2030-12-31']), ReviewFixtures::version('doctor_credentials', $renewal->id));

    expect(ReviewFixtures::refusal($accept))->toBe(['renewal_number_differs', 422])
        ->and(wp11b_registrations($doctor))->toBe([['verified', 'SAMPLE-11111'], ['pending', 'SAMPLE-22222']])
        ->and($doctor->refresh()->is_bookable)->toBeTrue()
        ->and(ReviewFixtures::notices($doctor->user_id))->toBe([]);

    app(CorrectBmdcNumber::class)->handle($this->reviewer, $doctor->id, 'sample 22222', 'as in the register', ReviewFixtures::version('doctors', $doctor->id));
    $accept();
    expect(wp11b_registrations($doctor))->toBe([['superseded', 'SAMPLE-11111'], ['verified', 'SAMPLE-22222']])
        ->and($doctor->refresh()->is_bookable)->toBeTrue();
});

it('lets a new registration with another number be refused, and one without a number be accepted', function (?string $number, array $choice, string $status): void {
    ReviewFixtures::templates('doctor.credential_renewal_verified', 'doctor.credential_renewal_rejected');
    $doctor = ReviewFixtures::doctor(values: ['bmdc_number' => 'SAMPLE-11111']);
    $renewal = ReviewFixtures::paper($doctor, 'bmdc_registration', values: ['number' => $number]);

    app(DecideCredential::class)->handle($this->reviewer, $doctor->id, $renewal->id, CredentialChoice::from($choice), ReviewFixtures::version('doctor_credentials', $renewal->id));
    expect($renewal->refresh()->status)->toBe($status);
})->with([
    'refused' => ['SAMPLE-22222', ['decision' => 'rejected', 'reason' => 'of another person'], 'rejected'],
    'without a number' => [null, ['decision' => 'verified', 'expires_on' => '2030-12-31'], 'verified'],
]);

describe('the page', function (): void {
    it('says beside the document whether the numbers are one', function (?string $onPaper, string $match): void {
        $doctor = ReviewFixtures::application(values: ['bmdc_number' => 'SAMPLE-11111']);
        wp11b_putNumber($doctor, $onPaper);

        $rows = collect(ReviewPages::open($this, "/admin/doctor-applications/{$doctor->id}", 'admin/doctor-applications/show')['credentials']);

        expect($rows->firstWhere('typeCode', 'bmdc_registration')['numberMatch'])->toBe($match)
            ->and($rows->where('typeCode', '<>', 'bmdc_registration')->pluck('numberMatch')->unique()->values()->all())->toBe([null]);
    })->with([
        'the same' => ['sample 11111', 'same'],
        'another' => ['SAMPLE-22222', 'other'],
        'none given' => [null, 'none'],
    ]);

    it('says when a document was accepted once and waits again', function (): void {
        $doctor = ReviewFixtures::application();
        // What group A leaves when the name or the number changed: the status says "waits", the two marks say "was accepted once".
        DB::table('doctor_credentials')->where('doctor_id', $doctor->id)->where('type', 'nid')->update(['verified_by' => $this->reviewer->id, 'verified_at' => '2027-01-10 00:00:00+00']);

        $rows = collect(ReviewPages::open($this, "/admin/doctor-applications/{$doctor->id}", 'admin/doctor-applications/show')['credentials']);

        expect($rows->pluck('wasAccepted', 'typeCode')->all())->toBe(['bmdc_registration' => false, 'degree_certificate' => false, 'nid' => true, 'background' => false]);
        // The marks are no acceptance: left without a choice, the document is missing.
        $choices = array_filter(ReviewFixtures::choices($doctor), fn (string $id): bool => DoctorCredential::query()->findOrFail($id)->type !== 'nid', ARRAY_FILTER_USE_KEY);
        expect(ReviewFixtures::refusal(fn () => wp11b_numberDecide($doctor, choices: $choices)))->toBe(['documents_missing', 422]);
    });

    it('shows the mismatch on the documents of a working doctor whose number was corrected', function (): void {
        $doctor = ReviewFixtures::doctor(values: ['bmdc_number' => 'SAMPLE-11111']);
        DB::table('doctors')->where('id', $doctor->id)->update(['bmdc_number' => 'SAMPLE-22222']);

        $rows = collect(ReviewPages::open($this, "/admin/doctors/{$doctor->id}?tab=credentials", 'admin/doctors/show')['credentials']['credentials']);

        expect($rows->firstWhere('typeCode', 'bmdc_registration')['numberMatch'])->toBe('other');
    });

    it('sends neither to the person the record is about', function (): void {
        $doctor = ReviewFixtures::application();
        DB::table('doctor_credentials')->where('doctor_id', $doctor->id)->where('type', 'nid')->update(['verified_by' => $this->reviewer->id, 'verified_at' => '2027-01-10 00:00:00+00']);
        ReviewPages::samePerson($this->reviewer, $doctor);

        $rows = collect(ReviewPages::open($this, "/admin/doctor-applications/{$doctor->id}", 'admin/doctor-applications/show')['credentials']);

        expect($rows->pluck('numberMatch')->unique()->values()->all())->toBe([null])
            ->and($rows->pluck('wasAccepted')->unique()->values()->all())->toBe([false]);
    });
});
