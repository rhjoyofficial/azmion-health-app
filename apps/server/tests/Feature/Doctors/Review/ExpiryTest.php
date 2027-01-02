<?php

declare(strict_types=1);

use App\Modules\Doctors\Actions\Review\ExpireCredentials;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Events\DoctorScheduleClashFound;
use App\Modules\Doctors\Jobs\ExpireCredentialsJob;
use App\Modules\Doctors\Jobs\SendDocumentMissingNoticesJob;
use App\Modules\Doctors\Jobs\WarnCredentialsJob;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorDocumentType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\ReviewFixtures;

/*
 * What the clock does to documents (plan-WP-11 decision 17 and 20; group B): a registration that ends takes the right to
 * work away the same night, and nobody is asked twice.
 */

beforeEach(function (): void {
    // Noon in Dhaka on 15 January 2027.
    $this->clock = AccessFixtures::boot();
    ReviewFixtures::templates('doctor.credential_due', 'doctor.credential_expired', 'doctor.document_missing');
});

/** A free time on the 16th: from before the end was known, so the plan itself makes none there. */
function wp11b_comingSlot(string $doctorId): string
{
    return (string) DB::table('slots')->insertGetId([
        'doctor_id' => $doctorId, 'speciality_id' => CalendarFixtures::primary($doctorId), 'starts_at' => CalendarFixtures::at('2027-01-16 20:00'), 'ends_at' => CalendarFixtures::at('2027-01-16 20:30'),
        'modes' => '{video}', 'status' => 'open', 'release_to' => 'open',
    ]);
}

function wp11b_run(object $job): void
{
    app()->call([$job, 'handle']);
}

describe('the night job', function (): void {
    it('ends the registration, the free times and the duty of the doctor, and keeps the times patients hold', function (): void {
        Event::fake([DoctorScheduleClashFound::class]);
        $doctor = ReviewFixtures::doctor('2027-01-15');
        CalendarFixtures::fee(CalendarFixtures::primary($doctor->id), 'video');
        CalendarFixtures::everyDay($doctor->id, '20:00', '21:00');
        DB::transaction(fn (): array => app(ReconcileSlots::class)->handle($doctor->id));
        $held = CalendarFixtures::slotAt($doctor->id, '2027-01-15 20:00');
        CalendarFixtures::hold($held);
        // One that is over at midnight and one that is still to come: a patient loses neither.
        CalendarFixtures::hold($coming = wp11b_comingSlot($doctor->id));
        $promised = [CalendarFixtures::promise($held), CalendarFixtures::promise($coming)];
        $shift = CalendarFixtures::shift([$doctor->id], '2027-01-15 22:00', '2027-01-16 04:00');
        DB::table('duty_shift_members')->where('duty_shift_id', $shift)->where('doctor_id', $doctor->id)->update(['availability' => 'available']);

        // Its last day is not over yet.
        wp11b_run(new ExpireCredentialsJob);
        expect($doctor->refresh()->is_bookable)->toBeTrue();

        // 00:05 on the 16th in Dhaka: still the 15th in UTC.
        $this->clock->set(CarbonImmutable::parse('2027-01-15 18:05:00', 'UTC'));
        wp11b_run(new ExpireCredentialsJob);

        expect($doctor->refresh()->is_bookable)->toBeFalse()
            ->and($doctor->status)->toBe('approved')
            ->and([CalendarFixtures::promise($held), CalendarFixtures::promise($coming)])->toBe($promised)
            ->and($doctor->credentials_valid_until)->toBeNull()
            ->and(DoctorCredential::query()->where('doctor_id', $doctor->id)->where('type', 'bmdc_registration')->value('status'))->toBe('expired')
            // The free time of last evening is over; every coming one is gone.
            ->and(DB::table('slots')->where('doctor_id', $doctor->id)->where('status', 'open')->where('starts_at', '>', '2027-01-15 18:05:00+00')->count())->toBe(0)
            ->and(DB::table('duty_shift_members')->where('duty_shift_id', $shift)->where('doctor_id', $doctor->id)->value('availability'))->toBe('off')
            ->and(AccessFixtures::audits('doctor_credential.expired'))->toHaveCount(1);
    });

    it('tells which held times need another doctor', function (): void {
        Event::fake([DoctorScheduleClashFound::class]);
        $doctor = ReviewFixtures::doctor('2027-01-20');
        CalendarFixtures::fee(CalendarFixtures::primary($doctor->id), 'video');
        CalendarFixtures::everyDay($doctor->id, '20:00', '21:00');
        DB::transaction(fn (): array => app(ReconcileSlots::class)->handle($doctor->id));
        $held = CalendarFixtures::slotAt($doctor->id, '2027-01-18 20:00');
        CalendarFixtures::hold($held);
        // The date was corrected backwards by hand; the job finds it over.
        DB::table('doctor_credentials')->where('doctor_id', $doctor->id)->where('type', 'bmdc_registration')->update(['expires_on' => '2027-01-14']);

        app(ExpireCredentials::class)->handle($doctor->id);

        expect(CalendarFixtures::state($held))->toBe(['held', 'void']);
        Event::assertDispatched(DoctorScheduleClashFound::class, fn (DoctorScheduleClashFound $e): bool => [$e->doctorId, $e->cause, $e->slotIds] === [$doctor->id, 'expired', [$held]]);
    });

    it('leaves the doctor at work when only another document ended', function (): void {
        $doctor = ReviewFixtures::doctor();
        $degree = ReviewFixtures::paper($doctor, 'degree_certificate', 'verified', ['expires_on' => '2027-01-14']);

        wp11b_run(new ExpireCredentialsJob);

        expect($degree->refresh()->status)->toBe('expired')->and($doctor->refresh()->is_bookable)->toBeTrue();
    });

    it('goes on after a doctor it cannot finish, and says so', function (): void {
        $first = ReviewFixtures::doctor('2027-01-14');
        $second = ReviewFixtures::doctor('2027-01-14');
        // The audit line of the first doctor's document cannot be written.
        $bad = DoctorCredential::query()->where('doctor_id', min($first->id, $second->id))->where('type', 'bmdc_registration')->sole();
        DB::unprepared(<<<SQL
            CREATE FUNCTION wp11b_refuse() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN IF NEW.id = ''{$bad->id}'' AND NEW.status = ''expired'' THEN RAISE EXCEPTION ''broken row''; END IF; RETURN NEW; END';
            CREATE TRIGGER wp11b_refuse BEFORE UPDATE ON doctor_credentials FOR EACH ROW EXECUTE FUNCTION wp11b_refuse();
            SQL);
        Exceptions::fake();

        wp11b_run(new ExpireCredentialsJob);

        $statuses = DoctorCredential::query()->where('type', 'bmdc_registration')->orderBy('doctor_id')->pluck('status')->all();
        expect($statuses)->toBe(['verified', 'expired']);
        Exceptions::assertReportedCount(1);
    });
});

describe('the morning job', function (): void {
    it('tells the doctor once before the last day and once after it', function (): void {
        ReviewFixtures::setting('doctors.credential_warn_days', 30);
        $doctor = ReviewFixtures::doctor('2027-02-14');

        wp11b_run(new WarnCredentialsJob);
        wp11b_run(new WarnCredentialsJob);
        expect(ReviewFixtures::notices($doctor->user_id))->toBe(['doctor.credential_due']);

        $this->clock->set(CarbonImmutable::parse('2027-02-15 02:00:00', 'UTC'));
        wp11b_run(new ExpireCredentialsJob);
        wp11b_run(new WarnCredentialsJob);
        wp11b_run(new WarnCredentialsJob);
        expect(ReviewFixtures::notices($doctor->user_id))->toBe(['doctor.credential_due', 'doctor.credential_expired']);
    });

    it('is silent one day too early, for a renewal that waits, and for a person who does not work here', function (Closure $given): void {
        ReviewFixtures::setting('doctors.credential_warn_days', 30);
        $doctor = $given();

        wp11b_run(new WarnCredentialsJob);

        expect(ReviewFixtures::notices($doctor->user_id))->toBe([]);
    })->with([
        'day 31' => [fn () => ReviewFixtures::doctor('2027-02-15')],
        'a renewal waits' => [function () {
            $doctor = ReviewFixtures::doctor('2027-02-01');
            $old = DoctorCredential::query()->where('doctor_id', $doctor->id)->where('type', 'bmdc_registration')->sole();
            ReviewFixtures::paper($doctor, 'bmdc_registration', 'pending', ['replaces_id' => $old->id]);

            return $doctor;
        }],
        'left' => [fn () => ReviewFixtures::doctor('2027-02-01', ['status' => 'left'])],
    ]);
});

describe('a document that is asked for later', function (): void {
    it('is asked of every doctor at work who lacks it, once, whatever happens to the switch', function (): void {
        $lacks = ReviewFixtures::doctor();
        $has = ReviewFixtures::doctor();
        $waits = ReviewFixtures::doctor();
        $gone = ReviewFixtures::doctor(values: ['status' => 'suspended']);
        $applicant = ReviewFixtures::application();
        $type = DoctorDocumentType::factory()->create(['code' => 'indemnity', 'is_required' => true, 'required_when' => 'always', 'is_active' => true]);
        ReviewFixtures::paper($has, 'indemnity', 'verified');
        ReviewFixtures::paper($waits, 'indemnity');

        wp11b_run(new SendDocumentMissingNoticesJob($type->code));
        wp11b_run(new SendDocumentMissingNoticesJob($type->code));

        expect(ReviewFixtures::notices($lacks->user_id))->toBe(['doctor.document_missing'])
            ->and(ReviewFixtures::notices($has->user_id))->toBe([])
            ->and(ReviewFixtures::notices($gone->user_id))->toBe([])
            ->and(ReviewFixtures::notices($applicant->user_id))->toBe([])
            ->and($lacks->refresh()->is_bookable)->toBeTrue();
    });

    it('tells nobody when the type was switched off again meanwhile', function (): void {
        $doctor = ReviewFixtures::doctor();
        DoctorDocumentType::factory()->create(['code' => 'indemnity', 'is_required' => true, 'required_when' => 'always', 'is_active' => false]);

        wp11b_run(new SendDocumentMissingNoticesJob('indemnity'));

        expect(ReviewFixtures::notices($doctor->user_id))->toBe([]);
    });
});
