<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Doctors\Actions\Review\CorrectCredentialDates;
use App\Modules\Doctors\Actions\Review\DecideCredential;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Events\DoctorScheduleClashFound;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorDocumentType;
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
 * A date typed wrong (review of W11-B, H2). A last day too far away keeps somebody at work after the licence is over, one too
 * near takes the work of a good doctor: the first is stopped at the door, and both can be corrected afterwards.
 */

beforeEach(function (): void {
    // Noon in Dhaka on 15 January 2027.
    AccessFixtures::boot();
    ReviewFixtures::templates('doctor.credential_renewal_verified');
    $this->reviewer = AccessFixtures::actor(['ML']);
});

function wp11b_dated(Doctor $doctor, string $type = 'bmdc_registration'): DoctorCredential
{
    return DoctorCredential::query()->where('doctor_id', $doctor->id)->where('type', $type)->where('status', 'verified')->sole();
}

function wp11b_correctDates(DoctorCredential $paper, ?string $endsOn, ?string $issuedOn = null, ?User $by = null, string $reason = 'the year was typed wrong', ?string $version = null): ?array
{
    return app(CorrectCredentialDates::class)->handle($by ?? test()->reviewer, $paper->doctor_id, $paper->id, $issuedOn, $endsOn, $reason,
        $version ?? ReviewFixtures::version('doctor_credentials', $paper->id));
}

/** A doctor with free times from 20:00 to 21:00 on every day. */
function wp11b_datedAtWork(string $validUntil): Doctor
{
    $doctor = ReviewFixtures::doctor($validUntil);
    CalendarFixtures::fee(CalendarFixtures::primary($doctor->id), 'video');
    CalendarFixtures::everyDay($doctor->id, '20:00', '21:00');
    DB::transaction(fn (): array => app(ReconcileSlots::class)->handle($doctor->id));

    return $doctor;
}

describe('the longest validity', function (): void {
    it('is the setting, counted from today, and the day itself is still taken', function (string $endsOn, ?string $code): void {
        $doctor = ReviewFixtures::doctor();
        $paper = ReviewFixtures::paper($doctor, 'bmdc_registration');
        $judge = fn () => app(DecideCredential::class)->handle($this->reviewer, $doctor->id, $paper->id, CredentialChoice::from(['decision' => 'verified', 'expires_on' => $endsOn]),
            ReviewFixtures::version('doctor_credentials', $paper->id));

        if ($code === null) {
            $judge();
            expect($paper->refresh()->status)->toBe('verified');

            return;
        }
        expect(ReviewFixtures::refusal($judge))->toBe([$code, 422])
            ->and($paper->refresh()->status)->toBe('pending')
            ->and($doctor->refresh()->credentials_valid_until?->format('Y-m-d'))->toBe('2030-12-31');
    })->with([
        'six years' => ['2033-01-15', null],
        'one day more' => ['2033-01-16', 'credential_too_long'],
        'two digits turned round' => ['2072-12-31', 'credential_too_long'],
    ]);

    it('follows the setting', function (): void {
        ReviewFixtures::setting('doctors.document_max_valid_years', 2);
        $doctor = ReviewFixtures::doctor();

        expect(ReviewFixtures::refusal(fn () => wp11b_correctDates(wp11b_dated($doctor), '2029-01-16')))->toBe(['credential_too_long', 422]);
        wp11b_correctDates(wp11b_dated($doctor), '2029-01-15');
        expect($doctor->refresh()->credentials_valid_until?->format('Y-m-d'))->toBe('2029-01-15');
    });

    it('holds for every kind of document that ends', function (): void {
        DoctorDocumentType::factory()->create(['code' => 'indemnity', 'has_expiry' => true, 'is_active' => true]);
        $doctor = ReviewFixtures::doctor();
        $paper = ReviewFixtures::paper($doctor, 'indemnity');

        expect(ReviewFixtures::refusal(fn () => app(DecideCredential::class)->handle($this->reviewer, $doctor->id, $paper->id,
            CredentialChoice::from(['decision' => 'verified', 'expires_on' => '2072-12-31']), ReviewFixtures::version('doctor_credentials', $paper->id))))->toBe(['credential_too_long', 422]);
    });
});

describe('a correction', function (): void {
    it('to an earlier day takes the free times after it, and says what is left standing', function (): void {
        Event::fake([DoctorScheduleClashFound::class]);
        $doctor = wp11b_datedAtWork('2032-12-31');
        CalendarFixtures::hold($before = CalendarFixtures::slotAt($doctor->id, '2027-01-16 20:00'));
        CalendarFixtures::hold($after = CalendarFixtures::slotAt($doctor->id, '2027-01-18 20:00'));
        $shift = CalendarFixtures::shift([$doctor->id], '2027-01-20 11:00', '2027-01-20 17:00');
        CalendarFixtures::shift([$doctor->id], '2027-01-16 11:00', '2027-01-16 17:00');
        $promised = CalendarFixtures::promise($after);
        DB::table('doctor_credentials')->where('id', wp11b_dated($doctor)->id)->update(['warned_at' => '2027-01-14 06:00:00+00']);

        $left = wp11b_correctDates($paper = wp11b_dated($doctor), '2027-01-16');

        expect($doctor->refresh()->is_bookable)->toBeTrue()
            ->and($doctor->credentials_valid_until?->format('Y-m-d'))->toBe('2027-01-16')
            ->and($paper->refresh()->warned_at)->toBeNull()
            ->and(array_unique(array_map(fn (string $start): string => substr($start, 0, 10), CalendarFixtures::starts($doctor->id))))->each->toBeLessThanOrEqual('2027-01-16')
            // What a patient holds stays as it was promised.
            ->and(CalendarFixtures::promise($after))->toBe($promised)
            ->and($left['until'])->toBe('2027-01-16')
            ->and(array_column($left['slots'], 'id'))->toBe([$after])
            ->and($left['slotCount'])->toBe(1)
            ->and(array_column($left['shifts'], 'id'))->toBe([$shift])
            ->and(CalendarFixtures::state($before)[0])->toBe('held');
        Event::assertDispatched(DoctorScheduleClashFound::class, fn (DoctorScheduleClashFound $e): bool => [$e->doctorId, $e->cause, $e->slotIds] === [$doctor->id, 'expired', [$after]]);
    });

    it('to a later day brings the free times back', function (): void {
        Event::fake([DoctorScheduleClashFound::class]);
        $doctor = wp11b_datedAtWork('2027-01-16');
        $few = count(CalendarFixtures::starts($doctor->id));

        $left = wp11b_correctDates(wp11b_dated($doctor), '2029-01-16');

        expect(count(CalendarFixtures::starts($doctor->id)))->toBeGreaterThan($few)
            ->and([$left['slots'], $left['shifts']])->toBe([[], []]);
        Event::assertNotDispatched(DoctorScheduleClashFound::class);
    });

    it('to a day that is over ends the document at once, and the work with it', function (): void {
        Event::fake([DoctorScheduleClashFound::class]);
        $doctor = wp11b_datedAtWork('2032-12-31');
        CalendarFixtures::hold($held = CalendarFixtures::slotAt($doctor->id, '2027-01-18 20:00'));
        $shift = CalendarFixtures::shift([$doctor->id], '2027-01-15 11:00', '2027-01-15 17:00');
        DB::table('duty_shift_members')->where('duty_shift_id', $shift)->where('doctor_id', $doctor->id)->update(['availability' => 'available']);

        $left = wp11b_correctDates($paper = wp11b_dated($doctor), '2027-01-14');

        expect($paper->refresh()->status)->toBe('expired')
            ->and($doctor->refresh()->only(['status', 'is_bookable', 'credentials_valid_until']))->toBe(['status' => 'approved', 'is_bookable' => false, 'credentials_valid_until' => null])
            ->and(CalendarFixtures::starts($doctor->id))->toBe([])
            ->and(DB::table('duty_shift_members')->where('duty_shift_id', $shift)->where('doctor_id', $doctor->id)->value('availability'))->toBe('off')
            ->and($left['until'])->toBeNull()
            ->and(array_column($left['slots'], 'id'))->toBe([$held])
            ->and(array_column($left['shifts'], 'id'))->toBe([$shift]);
        Event::assertDispatched(DoctorScheduleClashFound::class, fn (DoctorScheduleClashFound $e): bool => $e->cause === 'expired' && $e->slotIds === [$held]);
    });

    it('is written with both sides and the reason', function (): void {
        $doctor = ReviewFixtures::doctor('2032-12-31');
        wp11b_correctDates($paper = wp11b_dated($doctor), '2027-12-31', '2022-01-01');

        $lines = AccessFixtures::audits('doctor_credential.dates_corrected');
        expect($lines)->toHaveCount(1)
            ->and([$lines[0]->subject_id, $lines[0]->actor_user_id, $lines[0]->reason])->toBe([$paper->id, $this->reviewer->id, 'the year was typed wrong'])
            ->and(json_decode($lines[0]->before, true))->toMatchArray(['issued_on' => '2020-01-01', 'expires_on' => '2032-12-31'])
            ->and(json_decode($lines[0]->after, true))->toMatchArray(['issued_on' => '2022-01-01', 'expires_on' => '2027-12-31'])
            ->and($paper->refresh()->only(['status', 'verified_by']))->toBe(['status' => 'verified', 'verified_by' => $paper->verified_by]);

        // The same days again: nothing to correct, so nothing is written.
        wp11b_correctDates($paper, '2027-12-31', '2022-01-01');
        expect(AccessFixtures::audits('doctor_credential.dates_corrected'))->toHaveCount(1);
    });

    it('refuses days that cannot stand', function (?string $endsOn, ?string $issuedOn, string $code): void {
        $doctor = ReviewFixtures::doctor();

        expect(ReviewFixtures::refusal(fn () => wp11b_correctDates(wp11b_dated($doctor), $endsOn, $issuedOn)))->toBe([$code, 422])
            ->and(wp11b_dated($doctor)->only(['status']))->toBe(['status' => 'verified'])
            ->and($doctor->refresh()->credentials_valid_until?->format('Y-m-d'))->toBe('2030-12-31')
            ->and(AccessFixtures::audits('doctor_credential.dates_corrected'))->toBe([]);
    })->with([
        'too far away' => ['2072-12-31', null, 'credential_too_long'],
        'no real day' => ['2029-02-30', null, 'credential_date_wrong'],
        'issued tomorrow' => ['2029-01-31', '2027-01-16', 'credential_issued_later'],
        'over before it was issued' => ['2019-12-31', '2020-01-01', 'credential_issued_later'],
    ]);

    it('is for an accepted document alone', function (string $status): void {
        $paper = ReviewFixtures::paper(ReviewFixtures::doctor(), 'degree_certificate', $status);

        expect(ReviewFixtures::refusal(fn () => wp11b_correctDates($paper, '2029-01-01')))->toBe(['credential_not_accepted', 409])
            ->and($paper->refresh()->status)->toBe($status);
    })->with(['pending', 'rejected', 'expired', 'superseded']);

    it('needs the key, a fresh confirmation, a reason and the version of the page', function (): void {
        $doctor = ReviewFixtures::doctor();
        $paper = wp11b_dated($doctor);

        expect(fn () => wp11b_correctDates($paper, '2028-01-01', by: AccessFixtures::actor(['OPS'])))->toThrow(AuthorizationException::class)
            ->and(fn () => wp11b_correctDates($paper, '2028-01-01', by: AccessFixtures::actor(['ML'], stepUp: false)))->toThrow(AuthProblem::class);
        AccessFixtures::signIn($this->reviewer);
        expect(ReviewFixtures::refusal(fn () => wp11b_correctDates($paper, '2028-01-01', reason: ' ')))->toBe(['reason_missing', 422])
            ->and(fn () => wp11b_correctDates($paper, '2028-01-01', version: 'W/"00000000000000000000000000000000"'))->toThrow(StaleWrite::class)
            ->and(fn () => app(CorrectCredentialDates::class)->handle($this->reviewer, ReviewFixtures::doctor()->id, $paper->id, null, '2028-01-01', 'x', ReviewFixtures::version('doctor_credentials', $paper->id)))
            ->toThrow(ModelNotFoundException::class)
            ->and($doctor->refresh()->credentials_valid_until?->format('Y-m-d'))->toBe('2030-12-31');
    });

    it('is not for an application: its documents are judged with it', function (): void {
        $doctor = ReviewFixtures::application();
        $paper = ReviewFixtures::paper($doctor, 'other', 'verified');

        expect(ReviewFixtures::refusal(fn () => wp11b_correctDates($paper, '2029-01-01')))->toBe(['doctor_not_approved', 409]);
    });
});
