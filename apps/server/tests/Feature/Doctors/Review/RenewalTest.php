<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Modules\Doctors\Actions\Review\DecideCredential;
use App\Modules\Doctors\Actions\Review\ExpireCredentials;
use App\Modules\Doctors\Actions\Review\SetDoctorStatus;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Events\DoctorBookabilityChanged;
use App\Modules\Doctors\Events\DoctorScheduleClashFound;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Support\CredentialChoice;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\ReviewFixtures;

/*
 * One document of a doctor who works here: a renewal or a kind asked for later (plan-WP-11 decision 16; group B). The hard
 * part is that nothing is lost on the way: the doctor stays bookable and no free time disappears.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
    ReviewFixtures::templates('doctor.credential_renewal_verified', 'doctor.credential_renewal_rejected');
    $this->reviewer = AccessFixtures::actor(['ML']);
});

/** @param  array<string, string|null>  $choice */
function wp11b_judge(DoctorCredential $paper, array $choice, ?string $version = null): void
{
    app(DecideCredential::class)->handle(test()->reviewer, $paper->doctor_id, $paper->id, CredentialChoice::from($choice),
        $version ?? ReviewFixtures::version('doctor_credentials', $paper->id));
}

function wp11b_registrationOf(Doctor $doctor): DoctorCredential
{
    return DoctorCredential::query()->where('doctor_id', $doctor->id)->where('type', 'bmdc_registration')->where('status', 'verified')->sole();
}

it('puts the new registration in the place of the old one, and nothing is lost on the way', function (): void {
    Event::fake([DoctorBookabilityChanged::class]);
    $doctor = ReviewFixtures::doctor('2027-01-20');
    CalendarFixtures::fee(CalendarFixtures::primary($doctor->id), 'video');
    CalendarFixtures::everyDay($doctor->id, '10:00', '11:00');
    DB::transaction(fn (): array => app(ReconcileSlots::class)->handle($doctor->id));
    $before = DB::table('slots')->where('doctor_id', $doctor->id)->where('status', 'open')->orderBy('starts_at')->pluck('id')->all();
    $old = wp11b_registrationOf($doctor);
    $new = ReviewFixtures::paper($doctor, 'bmdc_registration', 'pending', ['replaces_id' => $old->id, 'expires_on' => '2032-01-20']);

    wp11b_judge($new, ['decision' => 'verified', 'note' => 'register seen']);

    expect($old->refresh()->status)->toBe('superseded')
        ->and($new->refresh()->only(['status', 'verified_by', 'check_note', 'warned_at']))
        ->toBe(['status' => 'verified', 'verified_by' => $this->reviewer->id, 'check_note' => 'register seen', 'warned_at' => null])
        ->and($doctor->refresh()->is_bookable)->toBeTrue()
        ->and($doctor->credentials_valid_until?->format('Y-m-d'))->toBe('2032-01-20')
        ->and(DB::table('slots')->whereIn('id', $before)->where('status', 'open')->count())->toBe(count($before))
        ->and($before)->not->toBe([])
        ->and(count(CalendarFixtures::starts($doctor->id)))->toBeGreaterThan(count($before))
        ->and(ReviewFixtures::notices($doctor->user_id))->toBe(['doctor.credential_renewal_verified']);
    Event::assertNotDispatched(DoctorBookabilityChanged::class);
});

it('leaves the old document in force when the new one is refused, and the doctor reads why', function (): void {
    $doctor = ReviewFixtures::doctor();
    $old = wp11b_registrationOf($doctor);
    $new = ReviewFixtures::paper($doctor, 'bmdc_registration', 'pending', ['replaces_id' => $old->id]);

    wp11b_judge($new, ['decision' => 'rejected', 'reason' => 'The picture is not readable']);

    expect($old->refresh()->status)->toBe('verified')
        ->and($new->refresh()->only(['status', 'check_note', 'verified_by']))->toBe(['status' => 'rejected', 'check_note' => 'The picture is not readable', 'verified_by' => null])
        ->and($doctor->refresh()->is_bookable)->toBeTrue()
        ->and(ReviewFixtures::notices($doctor->user_id))->toBe(['doctor.credential_renewal_rejected']);
});

it('brings a doctor back whose registration had ended', function (): void {
    $doctor = ReviewFixtures::doctor('2027-01-10');
    app(ExpireCredentials::class)->handle($doctor->id);
    expect($doctor->refresh()->is_bookable)->toBeFalse();
    $new = ReviewFixtures::paper($doctor, 'bmdc_registration', 'pending', ['expires_on' => '2030-01-10']);

    wp11b_judge($new, ['decision' => 'verified']);

    expect($doctor->refresh()->is_bookable)->toBeTrue();
});

it('does not bring a suspended doctor back', function (): void {
    $doctor = ReviewFixtures::doctor(values: ['status' => 'suspended']);
    $new = ReviewFixtures::paper($doctor, 'bmdc_registration', 'pending');

    wp11b_judge($new, ['decision' => 'verified']);

    expect($doctor->refresh()->only(['status', 'is_bookable']))->toBe(['status' => 'suspended', 'is_bookable' => false]);
});

it('keeps both certificates when a second degree is sent, and one NID', function (): void {
    $doctor = ReviewFixtures::doctor();
    $degree = ReviewFixtures::paper($doctor, 'degree_certificate');
    $nid = ReviewFixtures::paper($doctor, 'nid');
    wp11b_judge($degree, ['decision' => 'verified']);
    wp11b_judge($nid, ['decision' => 'verified']);

    $verified = fn (string $type): int => DoctorCredential::query()->where('doctor_id', $doctor->id)->where('type', $type)->where('status', 'verified')->count();
    expect($verified('degree_certificate'))->toBe(2)->and($verified('nid'))->toBe(1);
});

it('refuses dates that cannot stand, and writes nothing', function (array $choice, string $code): void {
    $doctor = ReviewFixtures::doctor();
    $new = ReviewFixtures::paper($doctor, 'bmdc_registration', 'pending', $choice['row'] ?? []);

    expect(ReviewFixtures::refusal(fn () => wp11b_judge($new, ['decision' => 'verified', ...$choice['typed'] ?? []])))->toBe([$code, 422])
        ->and($new->refresh()->status)->toBe('pending')
        ->and(wp11b_registrationOf($doctor)->id)->not->toBe($new->id)
        ->and($doctor->refresh()->is_bookable)->toBeTrue();
})->with([
    'no last day' => [['row' => ['expires_on' => null]], 'credential_end_missing'],
    'ended yesterday' => [['typed' => ['expires_on' => '2027-01-14']], 'credential_ended'],
    'ends today' => [['typed' => ['expires_on' => '2027-01-15']], 'credential_ended'],
    'given tomorrow' => [['typed' => ['issued_on' => '2027-01-16']], 'credential_issued_later'],
    'no day at all' => [['typed' => ['expires_on' => '2030-02-31']], 'credential_date_wrong'],
    'words for a day' => [['typed' => ['issued_on' => "2020-01-01' OR 1=1"]], 'credential_date_wrong'],
]);

/** A doctor with free times from 20:00 to 21:00, and patients who hold one on the 16th and one on the 18th. */
function wp11b_heldTimes(string $validUntil): array
{
    $doctor = ReviewFixtures::doctor($validUntil);
    CalendarFixtures::fee(CalendarFixtures::primary($doctor->id), 'video');
    CalendarFixtures::everyDay($doctor->id, '20:00', '21:00');
    DB::transaction(fn (): array => app(ReconcileSlots::class)->handle($doctor->id));
    CalendarFixtures::hold($soon = CalendarFixtures::slotAt($doctor->id, '2027-01-16 20:00'));
    CalendarFixtures::hold($later = CalendarFixtures::slotAt($doctor->id, '2027-01-18 20:00'));

    return [$doctor, $soon, $later];
}

it('says nothing of held times again when the end did not move', function (string $change): void {
    [$doctor] = wp11b_heldTimes('2030-12-31');
    app(SetDoctorStatus::class)->handle($this->reviewer, $doctor->id, $change, 'x', ReviewFixtures::version('doctors', $doctor->id));
    Event::fake([DoctorScheduleClashFound::class]);

    wp11b_judge(ReviewFixtures::paper($doctor, 'degree_certificate'), ['decision' => 'verified']);
    wp11b_judge(ReviewFixtures::paper($doctor, 'nid'), ['decision' => 'rejected', 'reason' => 'x']);
    // A later end takes nothing from anybody.
    wp11b_judge(ReviewFixtures::paper($doctor, 'bmdc_registration'), ['decision' => 'verified', 'expires_on' => '2031-12-31']);

    Event::assertNotDispatched(DoctorScheduleClashFound::class);
})->with(['suspend', 'hide']);

it('says which held times a renewal with an earlier end leaves without a doctor, and no other', function (): void {
    [$doctor, , $later] = wp11b_heldTimes('2030-12-31');
    Event::fake([DoctorScheduleClashFound::class]);

    wp11b_judge(ReviewFixtures::paper($doctor, 'bmdc_registration'), ['decision' => 'verified', 'expires_on' => '2027-01-17']);

    Event::assertDispatchedTimes(DoctorScheduleClashFound::class, 1);
    Event::assertDispatched(DoctorScheduleClashFound::class, fn (DoctorScheduleClashFound $e): bool => [$e->doctorId, $e->cause, $e->slotIds] === [$doctor->id, 'expired', [$later]]);
});

it('refuses the text of the other box: the reviewer thought somebody else would read it', function (array $choice): void {
    $doctor = ReviewFixtures::doctor();
    $new = ReviewFixtures::paper($doctor, 'nid');

    expect(ReviewFixtures::refusal(fn () => wp11b_judge($new, $choice)))->toBe(['credential_text_misplaced', 422])
        ->and($new->refresh()->check_note)->toBeNull();
})->with([
    'a reason on an accepted one' => [['decision' => 'verified', 'reason' => 'x']],
    'a note on a refused one' => [['decision' => 'rejected', 'reason' => 'x', 'note' => 'for colleagues']],
]);

it('refuses a refusal without a reason', function (): void {
    $new = ReviewFixtures::paper(ReviewFixtures::doctor(), 'nid');

    expect(ReviewFixtures::refusal(fn () => wp11b_judge($new, ['decision' => 'rejected', 'reason' => '   '])))->toBe(['reason_missing', 422]);
});

it('decides a document once', function (): void {
    $new = ReviewFixtures::paper(ReviewFixtures::doctor(), 'nid');
    $version = ReviewFixtures::version('doctor_credentials', $new->id);
    wp11b_judge($new, ['decision' => 'rejected', 'reason' => 'x']);

    expect(fn () => wp11b_judge($new, ['decision' => 'verified'], $version))->toThrow(StaleWrite::class)
        ->and(ReviewFixtures::refusal(fn () => wp11b_judge($new, ['decision' => 'verified'])))->toBe(['credential_already_decided', 409])
        ->and($new->refresh()->status)->toBe('rejected');
});

it('never judges the document of an application: that is the decision of the application', function (string $status): void {
    $doctor = ReviewFixtures::application($status);
    $paper = DoctorCredential::query()->where('doctor_id', $doctor->id)->firstOrFail();

    expect(ReviewFixtures::refusal(fn () => wp11b_judge($paper, ['decision' => 'verified'])))->toBe(['doctor_not_approved', 409])
        ->and($paper->refresh()->status)->toBe('pending');
})->with(['draft', 'applied', 'under_review', 'changes_requested', 'rejected']);

it('does not find a document under another doctor', function (): void {
    $paper = ReviewFixtures::paper(ReviewFixtures::doctor(), 'nid');
    $other = ReviewFixtures::doctor();

    expect(fn () => app(DecideCredential::class)->handle($this->reviewer, $other->id, $paper->id, CredentialChoice::from(['decision' => 'verified']),
        ReviewFixtures::version('doctor_credentials', $paper->id)))->toThrow(ModelNotFoundException::class)
        ->and($paper->refresh()->status)->toBe('pending');
});

it('needs the key and a fresh confirmation', function (): void {
    $paper = ReviewFixtures::paper(ReviewFixtures::doctor(), 'nid');

    $this->reviewer = AccessFixtures::actor(['OPS']);
    expect(fn () => wp11b_judge($paper, ['decision' => 'verified']))->toThrow(AuthorizationException::class);
    $this->reviewer = AccessFixtures::actor(['ML'], stepUp: false);
    expect(fn () => wp11b_judge($paper, ['decision' => 'verified']))->toThrow(AuthProblem::class)
        ->and($paper->refresh()->status)->toBe('pending');
});

it('writes both sides into the audit, and never a number in full', function (): void {
    $doctor = ReviewFixtures::doctor(values: ['bmdc_number' => 'A-98765']);
    $new = ReviewFixtures::paper($doctor, 'bmdc_registration', 'pending', ['number' => 'A-98765', 'expires_on' => '2031-05-05']);
    wp11b_judge($new, ['decision' => 'verified', 'note' => 'seen']);

    $line = collect(AccessFixtures::audits('doctor_credential.decided'))->firstWhere('subject_id', $new->id);
    expect(json_decode($line->before, true)['status'])->toBe('pending')
        ->and(json_decode($line->after, true)['status'])->toBe('verified')
        ->and($line->actor_user_id)->toBe($this->reviewer->id)
        ->and($line->before.$line->after)->not->toContain('98765');
});
