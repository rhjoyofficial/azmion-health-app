<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureRun;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Doctors\Actions\Application\SubmitProfileChange;
use App\Modules\Doctors\Actions\Catalogue\SaveSpeciality;
use App\Modules\Doctors\Actions\Review\DecideApplication;
use App\Modules\Doctors\Actions\Review\DecideCredential;
use App\Modules\Doctors\Actions\Review\DecideProfileChange;
use App\Modules\Doctors\Actions\Review\EraseDoctorApplication;
use App\Modules\Doctors\Actions\Review\ExpireCredentials;
use App\Modules\Doctors\Actions\Review\SetApplicationRetention;
use App\Modules\Doctors\Actions\Review\SetDoctorStatus;
use App\Modules\Doctors\Actions\Review\UpdateDoctorIdentity;
use App\Modules\Doctors\Actions\Roster\SetDutyStatus;
use App\Modules\Doctors\Actions\Schedule\AddScheduleException;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Actions\Schedule\SaveWeeklyPlan;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Enums\ErasureOutcome;
use App\Modules\Doctors\Enums\ExceptionKind;
use App\Modules\Doctors\Jobs\DeleteApplicationFilesJob;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Doctors\Support\CredentialChoice;
use App\Modules\Doctors\Support\DoctorConsentStatus;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\ErasureDay;
use App\Modules\Doctors\Support\ShiftLock;
use App\Modules\Foundation\Actions\GrantRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\ReviewFixtures;
use Tests\Support\ReviewRaces;
use Tests\Support\ScheduleFixtures;

/*
 * The races of the review (plan-WP-11, Proof, numbers 1, 2, 16, 17, 21, 22, 27, 30, 37 and 40): two connections that commit, at
 * READ COMMITTED and at REPEATABLE READ (ReviewRaces). Who may act is not under test: every key and a fresh second step.
 *
 * The duty switch, the switch of a speciality and the doctor's own save of a profile are the real Actions of the other
 * groups, and race 37 has the real eraser of group 3b. One stands in: wp11b_publishShift() for the publish of group E1 (its
 * locks, the mark, the new version; the Action asks more, none of it about this race).
 */

beforeEach(function (): void {
    $marker = (string) Str::uuid7();
    usleep(2_000);
    TestClock::install('2027-01-15 06:00:00');
    $this->races = ReviewRaces::open($marker);
    FactorsFixtures::allowSettings();
    [$this->one, $this->two] = ReviewRaces::committed(function (): array {
        // The text every doctor agrees to, published: without one nobody is approved and nobody goes on duty.
        DB::table('consent_documents')->insert(['id' => (string) Str::uuid7(), 'key' => DoctorConsentStatus::DOCUMENT_KEY, 'locale' => 'bn',
            'version' => (int) DB::table('consent_documents')->where('key', DoctorConsentStatus::DOCUMENT_KEY)->max('version') + 1, 'audience' => 'doctor',
            'purposes' => '{terms}', 'is_required' => true, 'title' => 'Race', 'body' => 'Race', 'status' => 'published', 'published_at' => '2027-01-01 00:00:00+00']);
        ReviewFixtures::templates('doctor.application_approved', 'doctor.application_rejected', 'doctor.application_changes_requested', 'security.doctor_approved',
            'doctor.status_suspended', 'doctor.shift_swap_closed', 'doctor.credential_renewal_verified', 'doctor.profile_change_decided', 'staff.doctor_application_waiting');

        return [AccessFixtures::staff(['ML'], 'Reviewer One'), AccessFixtures::staff(['ML'], 'Reviewer Two')];
    });
});

afterEach(fn () => $this->races->close());

/** The decision on the page of this version, or of the version that is there when it starts. */
function wp11b_raceDecide(User $by, string $doctorId, ?string $version = null, string $decision = 'approve'): string
{
    $doctor = Doctor::query()->findOrFail($doctorId);
    $choices = $decision === 'approve' ? array_map(CredentialChoice::from(...), ReviewFixtures::choices($doctor)) : [];

    return app(DecideApplication::class)->handle($by, $doctorId, $decision, ReviewFixtures::ticks(), $choices,
        $decision === 'approve' ? null : 'not complete', $version ?? ReviewFixtures::version('doctors', $doctorId));
}

/** @return array{string, bool, int, int} status, bookable, reviews, live DOC grants */
function wp11b_raceState(string $doctorId): array
{
    $row = DB::table('doctors')->where('id', $doctorId)->sole();

    return [$row->status, (bool) $row->is_bookable, DB::table('doctor_approval_reviews')->where('doctor_id', $doctorId)->count(),
        DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_id', $row->user_id)->where('code', 'DOC')->whereNull('revoked_at')->count()];
}

/** @param  array<string, mixed>  $values */
function wp11b_raceApplication(array $values = []): string
{
    return ReviewFixtures::application('under_review', ['id' => ReviewRaces::id(), ...$values])->id;
}

/** @param  array<string, mixed>  $values */
function wp11b_raceDoctor(array $values = [], string $validUntil = '2030-12-31'): string
{
    return ReviewFixtures::doctor($validUntil, ['id' => ReviewRaces::id(), ...$values])->id;
}

/** The doctor's own duty switch, the real Action. False: refused, whatever the reason. */
function wp11b_goOnDuty(string $doctorId): bool
{
    try {
        app(SetDutyStatus::class)->handle(User::query()->findOrFail(DB::table('doctors')->where('id', $doctorId)->value('user_id')), DutyAvailability::Available);
    } catch (DoctorProblem|AuthorizationException) {
        return false;
    }

    return true;
}

/** @return list<string> the availability of the doctor's seats; empty when there is none */
function wp11b_onDuty(string $doctorId): array
{
    return DB::table('duty_shift_members')->where('doctor_id', $doctorId)->pluck('availability')->all();
}

/** Group E1's publish: the locks with the version of the page, the mark, the new version. */
function wp11b_publishShift(string $shiftId, string $version): void
{
    ShiftLock::take($shiftId, $version);
    CalendarFixtures::publish($shiftId);
    ShiftLock::touch($shiftId);
}

/** What the night job does with one application, the real eraser (group 3b). False: it is not due, seen under the lock. */
function wp11b_wipe(string $doctorId): bool
{
    return app(EraseDoctorApplication::class)->handle($doctorId, fn (Doctor $now): ?ErasureRun => app(ErasureDay::class)->run($now, (string) Str::uuid7())) === ErasureOutcome::Erased;
}

/** The catalogue switches a speciality off, the real Action. False: refused, a doctor at work has it as the primary one. */
function wp11b_switchOff(string $specialityId): bool
{
    $values = (array) DB::table('specialities')->where('id', $specialityId)->first(['name_en', 'name_bn', 'department_id', 'is_gp', 'sort', 'is_active']);
    try {
        app(SaveSpeciality::class)->update($specialityId, [...$values, 'is_active' => false], ReviewFixtures::version('specialities', $specialityId), 'not offered any more');
    } catch (ValidationException) {
        return false;
    }

    return true;
}

function wp11b_raceStatus(User $by, string $doctorId, string $action, ?string $version = null): void
{
    app(SetDoctorStatus::class)->handle($by, $doctorId, $action, 'complaint in review', $version ?? ReviewFixtures::version('doctors', $doctorId));
}

it('race 1: two reviewers decide one application from one page: one decision, the other is refused', function (string $level, string $first, string $second, array $ends): void {
    $doctor = ReviewRaces::committed(fn (): string => wp11b_raceApplication());
    $page = ReviewRaces::onFirst(fn (): string => ReviewFixtures::version('doctors', $doctor));

    $answer = ReviewRaces::run($level, fn () => wp11b_raceDecide($this->one, $doctor, $page, $first), fn () => wp11b_raceDecide($this->two, $doctor, $page, $second), fn (): array => wp11b_raceState($doctor));

    expect($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toBe(StaleWrite::CODE)
        ->and(ReviewRaces::onFirst(fn (): array => wp11b_raceState($doctor)))->toBe($ends);
})->with(ReviewRaces::LEVELS)->with([
    'approved, then rejected' => ['approve', 'reject', ['approved', true, 1, 1]],
    'rejected, then approved' => ['reject', 'approve', ['rejected', false, 1, 0]],
    'approved twice' => ['approve', 'approve', ['approved', true, 1, 1]],
]);

it('race 2: two applications with one BMDC number are approved at once: one doctor works here', function (string $level): void {
    [$a, $b] = ReviewRaces::committed(fn (): array => [
        wp11b_raceApplication(['bmdc_number' => 'SAMPLE-RACE-7']),
        wp11b_raceApplication(['bmdc_number' => 'sample race 7', 'is_sample' => false]),
    ]);

    $answer = ReviewRaces::run($level, fn () => wp11b_raceDecide($this->one, $a), fn () => wp11b_raceDecide($this->two, $b), fn (): array => wp11b_raceState($b));

    expect($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toBe('bmdc_number_in_use')
        ->and(ReviewRaces::onFirst(fn (): array => wp11b_raceState($a)))->toBe(['approved', true, 1, 1])
        ->and(ReviewRaces::onFirst(fn (): array => wp11b_raceState($b)))->toBe(['under_review', false, 0, 0]);
})->with(ReviewRaces::LEVELS);

it('race 16: a renewal is accepted while the expiry job runs: the doctor works on, and no time was blocked', function (string $level, bool $verifyFirst): void {
    [$doctor, $renewal] = ReviewRaces::committed(function (): array {
        $doctor = wp11b_raceDoctor(validUntil: '2027-01-14');
        CalendarFixtures::fee(CalendarFixtures::primary($doctor), 'video');
        CalendarFixtures::everyDay($doctor, '20:00', '21:00');
        app(ReconcileSlots::class)->handle($doctor);

        return [$doctor, ReviewFixtures::paper(Doctor::query()->findOrFail($doctor), 'bmdc_registration')->id];
    });
    $page = ReviewRaces::onFirst(fn (): string => ReviewFixtures::version('doctor_credentials', $renewal));
    $verify = function () use ($doctor, $renewal, $page): void {
        app(DecideCredential::class)->handle($this->one, $doctor, $renewal, CredentialChoice::from(['decision' => 'verified', 'expires_on' => '2030-12-31']), $page);
    };
    $expire = fn (): int => app(ExpireCredentials::class)->handle($doctor);

    $answer = ReviewRaces::run($level, $verifyFirst ? $verify : $expire, $verifyFirst ? $expire : $verify, fn (): array => [
        DB::table('doctor_credentials')->where('doctor_id', $doctor)->where('type', 'bmdc_registration')->orderBy('id')->pluck('status')->all(),
    ]);

    [$row, $papers, $slots] = ReviewRaces::onFirst(fn (): array => [
        DB::table('doctors')->where('id', $doctor)->sole(),
        DB::table('doctor_credentials')->where('doctor_id', $doctor)->where('type', 'bmdc_registration')->orderBy('id')->pluck('status')->all(),
        DB::table('slots')->where('doctor_id', $doctor)->pluck('status')->countBy()->all(),
    ]);
    expect($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toBeNull()
        ->and([(bool) $row->is_bookable, $row->credentials_valid_until])->toBe([true, '2030-12-31'])
        ->and($papers)->toBe([$verifyFirst ? 'superseded' : 'expired', 'verified'])
        ->and($slots)->not->toHaveKey('blocked')
        ->and($slots['open'] ?? 0)->toBeGreaterThan(0);
})->with(ReviewRaces::LEVELS)->with(['the reviewer first' => true, 'the job first' => false]);

it('races 17, 21 and 22: the work is taken away while the doctor goes on duty: not on duty at the end, or the leaving is refused', function (string $level, string $how, bool $dutyFirst): void {
    // Nobody leaves in the middle of a shift, and nobody goes on duty outside one: the leaving first needs a shift to come.
    $isLater = $how === 'mark_left' && ! $dutyFirst;
    $doctor = ReviewRaces::committed(function () use ($how, $isLater): string {
        $doctor = wp11b_raceDoctor(validUntil: $how === 'expire' ? '2027-01-14' : '2030-12-31');
        app(GrantRole::class)->handle(Doctor::query()->findOrFail($doctor)->user()->sole(), 'DUT', AccessFixtures::staff(['ADM']));

        $shift = CalendarFixtures::shift([$doctor], $isLater ? '2027-01-15 13:00' : '2027-01-15 11:00', '2027-01-15 16:00');
        if ($how === 'expire') {
            // On duty since yesterday, when the registration still held; the switch itself asks for the day and refuses today.
            DB::table('duty_shift_members')->where('duty_shift_id', $shift)->where('doctor_id', $doctor)->update(['availability' => 'available']);
        }

        return $doctor;
    });
    $duty = fn (): bool => wp11b_goOnDuty($doctor);
    $take = function () use ($how, $doctor): string {
        $how === 'expire' ? app(ExpireCredentials::class)->handle($doctor) : wp11b_raceStatus($this->one, $doctor, $how);

        return 'done';
    };

    $answer = ReviewRaces::run($level, $dutyFirst ? $duty : $take, $dutyFirst ? $take : $duty, fn (): array => [wp11b_onDuty($doctor), DB::table('doctors')->where('id', $doctor)->value('status')]);

    if ($how === 'mark_left' && $dutyFirst) {
        expect([$answer['waited'], $answer['error']])->toBe([true, 'on_shift_now'])
            ->and(ReviewRaces::onFirst(fn (): array => [wp11b_onDuty($doctor), ...array_slice(wp11b_raceState($doctor), 0, 2)]))->toBe([['available'], 'approved', true]);

        return;
    }
    expect($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toBeNull()
        ->and($answer['value'])->toBe($dutyFirst ? 'done' : false)
        ->and(ReviewRaces::onFirst(fn (): array => wp11b_onDuty($doctor)))->toBe($how === 'mark_left' ? [] : ['off'])
        ->and(ReviewRaces::onFirst(fn (): bool => (bool) DB::table('doctors')->where('id', $doctor)->value('is_bookable')))->toBeFalse();
})->with(ReviewRaces::LEVELS)->with([
    'race 17, a suspension' => 'suspend',
    'race 21, the expiry job' => 'expire',
    'race 22, mark as left' => 'mark_left',
])->with(['on duty first' => true, 'on duty second' => false]);

it('race 27: with two approvers, two approvals at once make one approval and never one person twice', function (string $level, bool $samePerson): void {
    $doctor = ReviewRaces::committed(function (): string {
        ReviewFixtures::setting('doctors.approval.second_approver', true);

        return wp11b_raceApplication();
    });
    $second = $samePerson ? $this->one : $this->two;
    $page = ReviewRaces::onFirst(fn (): string => ReviewFixtures::version('doctors', $doctor));

    $answer = ReviewRaces::run($level, fn () => wp11b_raceDecide($this->one, $doctor, $page), fn () => wp11b_raceDecide($second, $doctor, $page), fn (): array => wp11b_raceState($doctor));

    // The second one decided on a page without the first approval, so that page is refused and nobody is approved yet.
    expect($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toBe(StaleWrite::CODE)
        ->and(ReviewRaces::onFirst(fn (): array => wp11b_raceState($doctor)))->toBe(['under_review', false, 1, 0]);

    if ($samePerson) {
        expect(ReviewFixtures::refusal(fn () => ReviewRaces::committed(fn () => wp11b_raceDecide($second, $doctor))))->toBe(['second_approver_must_differ', 409])
            ->and(ReviewRaces::onFirst(fn (): array => wp11b_raceState($doctor)))->toBe(['under_review', false, 1, 0]);

        return;
    }
    ReviewRaces::committed(fn () => wp11b_raceDecide($second, $doctor));
    expect(ReviewRaces::onFirst(fn (): array => wp11b_raceState($doctor)))->toBe(['approved', true, 2, 1]);
})->with(ReviewRaces::LEVELS)->with(['two reviewers' => false, 'the same one' => true]);

it('race 30: a profile change is decided while the doctor sends another: the words nobody read are never accepted', function (string $level, bool $sendFirst): void {
    $doctor = ReviewRaces::committed(fn (): string => wp11b_raceDoctor(['bio_en' => 'old', 'pending_bio_en' => 'read', 'pending_submitted_at' => '2027-01-14 06:00:00+00']));
    $page = ReviewRaces::onFirst(fn (): string => ReviewFixtures::version('doctors', $doctor));
    $decide = function () use ($doctor, $page): void {
        app(DecideProfileChange::class)->handle($this->one, $doctor, true, null, $page);
    };
    $send = function () use ($doctor): void {
        app(SubmitProfileChange::class)->handle(Doctor::query()->findOrFail($doctor)->user, ['bio_en' => 'not read'], null);
    };

    $answer = ReviewRaces::run($level, $sendFirst ? $send : $decide, $sendFirst ? $decide : $send, fn (): array => (array) DB::table('doctors')->where('id', $doctor)->first(['bio_en', 'pending_bio_en']));

    expect($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toBe($sendFirst ? StaleWrite::CODE : null)
        ->and(ReviewRaces::onFirst(fn (): array => (array) DB::table('doctors')->where('id', $doctor)->first(['bio_en', 'pending_bio_en'])))
        ->toBe(['bio_en' => $sendFirst ? 'old' : 'read', 'pending_bio_en' => 'not read']);
})->with(ReviewRaces::LEVELS)->with(['the doctor first' => true, 'the reviewer first' => false]);

it('race 37: "keep longer" is saved while the application is wiped: kept, or gone and refused', function (string $level, bool $keepFirst): void {
    $doctor = ReviewRaces::committed(function (): string {
        ReviewFixtures::setting('retention.doctor_applications.rejected_days', 30);
        $doctor = ReviewFixtures::application('rejected', ['id' => ReviewRaces::id()])->id;
        DB::table('doctor_status_history')->insert(['doctor_id' => $doctor, 'from_status' => 'under_review', 'to_status' => 'rejected',
            'changed_at' => '2026-12-01 06:00:00+00', 'changed_by' => $this->one->id, 'reason' => 'not complete']);

        return $doctor;
    });
    $page = ReviewRaces::onFirst(fn (): string => ReviewFixtures::version('doctors', $doctor));
    $keep = function () use ($doctor, $page): string {
        app(SetApplicationRetention::class)->handle($this->one, $doctor, null, '2027-06-30', 'agreed by phone', $page);

        return 'kept';
    };
    Queue::fake([DeleteApplicationFilesJob::class]);
    $wipe = fn (): string => wp11b_wipe($doctor) ? 'wiped' : 'left alone';

    $answer = ReviewRaces::run($level, $keepFirst ? $keep : $wipe, $keepFirst ? $wipe : $keep, fn (): array => (array) DB::table('doctors')->where('id', $doctor)->first(['erased_at', 'erase_after']));

    $row = ReviewRaces::onFirst(fn (): object => DB::table('doctors')->where('id', $doctor)->sole());
    expect($answer['waited'])->toBeTrue()
        ->and($answer['value'])->toBe($keepFirst ? 'left alone' : null)
        // Either word means that the save changed nothing: the page is old, or the application is gone.
        ->and($answer['error'])->toBeIn($keepFirst ? [null] : ['not_found', StaleWrite::CODE])
        ->and($row->erased_at === null)->toBe($keepFirst)
        ->and($row->erase_after === null)->toBe(! $keepFirst);
})->with(ReviewRaces::LEVELS)->with(['the save first' => true, 'the wipe first' => false]);

it('race 40: a doctor is marked as left while a shift they supervise is published: never a shift without a supervisor', function (string $level, bool $publishFirst): void {
    [$doctor, $shift] = ReviewRaces::committed(function (): array {
        $doctor = wp11b_raceDoctor();
        $shift = CalendarFixtures::shift([CalendarFixtures::doctor()], '2027-01-18 09:00', '2027-01-18 13:00', published: false);
        DB::table('duty_shift_members')->where('duty_shift_id', $shift)->where('role', 'supervisor')->update(['doctor_id' => $doctor]);

        return [$doctor, $shift];
    });
    $page = (string) ReviewRaces::onFirst(fn (): ?string => ETag::of('duty_shifts', $shift));
    $version = ReviewRaces::onFirst(fn (): string => ReviewFixtures::version('doctors', $doctor));
    $publish = fn () => wp11b_publishShift($shift, $page);
    $leave = fn () => wp11b_raceStatus($this->one, $doctor, 'mark_left', $version);
    $seen = fn (): array => [
        DB::table('doctors')->where('id', $doctor)->value('status'),
        DB::table('duty_shift_members')->where('duty_shift_id', $shift)->where('role', 'supervisor')->pluck('doctor_id')->all(),
        DB::table('duty_shifts')->where('id', $shift)->value('published_at') !== null,
        wp11b_raceState($doctor)[3],
    ];

    $answer = ReviewRaces::run($level, $publishFirst ? $publish : $leave, $publishFirst ? $leave : $publish, $seen);

    expect($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toBe($publishFirst ? 'supervises_shifts' : StaleWrite::CODE)
        ->and(ReviewRaces::onFirst($seen))->toBe($publishFirst ? ['approved', [$doctor], true, 1] : ['left', [], false, 0]);
})->with(ReviewRaces::LEVELS)->with(['the publish first' => true, 'left first' => false]);

it('a speciality is switched off while a doctor with it is approved: nobody works in one that is off', function (bool $approveFirst): void {
    [$doctor, $speciality] = ReviewRaces::committed(function (): array {
        Speciality::factory()->gp()->create(); // One for general practice always stays.
        $doctor = wp11b_raceApplication();

        return [$doctor, CalendarFixtures::primary($doctor)];
    });
    $approve = fn (): string => wp11b_raceDecide($this->one, $doctor);
    $off = fn (): bool => wp11b_switchOff($speciality);

    $answer = ReviewRaces::run('READ COMMITTED', $approveFirst ? $approve : $off, $approveFirst ? $off : $approve, fn (): array => wp11b_raceState($doctor));

    expect($answer['waited'])->toBeTrue()
        ->and([$answer['value'], $answer['error']])->toBe($approveFirst ? [false, null] : [null, 'primary_speciality_missing'])
        ->and(ReviewRaces::onFirst(fn (): array => wp11b_raceState($doctor)))->toBe($approveFirst ? ['approved', true, 1, 1] : ['under_review', false, 0, 0])
        ->and(ReviewRaces::onFirst(fn (): bool => (bool) DB::table('specialities')->where('id', $speciality)->value('is_active')))->toBe($approveFirst);
    // The isolation level of the app. A shared lock writes nothing, so REPEATABLE READ would not see the approval; no part of the app uses it.
})->with(['the approval first' => true, 'the switch first' => false]);

it('a speciality is switched off while a doctor comes back to work with it: not on sale at the end', function (): void {
    [$doctor, $speciality] = ReviewRaces::committed(function (): array {
        $doctor = wp11b_raceDoctor(['status' => 'suspended']);

        return [$doctor, CalendarFixtures::primary($doctor)];
    });
    // The switch as it would be without its own question: the recompute alone must hold.
    $off = fn (): int => DB::table('specialities')->where('id', $speciality)->update(['is_active' => false]);

    $answer = ReviewRaces::run('READ COMMITTED', $off, function () use ($doctor): string {
        wp11b_raceStatus($this->one, $doctor, 'reinstate');

        return 'done';
    }, fn (): array => wp11b_raceState($doctor));

    expect([$answer['waited'], $answer['value'], $answer['error']])->toBe([true, 'done', null])
        ->and(ReviewRaces::onFirst(fn (): array => array_slice(wp11b_raceState($doctor), 0, 2)))->toBe(['approved', false]);
});

/** The doctor puts working hours or extra hours in this speciality into the calendar, the real Actions. */
function wp11b_raceHours(string $doctorId, string $specialityId, bool $isExtra): string
{
    $doctor = User::query()->findOrFail(DB::table('doctors')->where('id', $doctorId)->value('user_id'));
    $isExtra
        ? app(AddScheduleException::class)->handle($doctorId, ScheduleFixtures::exception(ExceptionKind::ExtraHours, '2027-01-20 18:00', '2027-01-20 19:00', ['speciality_id' => $specialityId]), $doctor)
        : app(SaveWeeklyPlan::class)->handle($doctorId, '2027-01-15', [ScheduleFixtures::block(3, '18:00', '19:00', values: ['speciality_id' => $specialityId])], '0', $doctor);

    return 'saved';
}

it('a speciality is taken away while the doctor plans hours in it: never on sale in one that is not theirs', function (string $level, bool $isExtra, bool $hoursFirst): void {
    [$doctor, $main, $second] = ReviewRaces::committed(function (): array {
        $doctor = wp11b_raceDoctor();
        DB::table('doctor_specialities')->insert(['doctor_id' => $doctor, 'speciality_id' => $second = CalendarFixtures::speciality(), 'is_primary' => false]);
        CalendarFixtures::fee($second, 'video');
        app(ReconcileSlots::class)->handle($doctor);

        return [$doctor, CalendarFixtures::primary($doctor), $second];
    });
    $page = ReviewRaces::onFirst(fn (): string => ReviewFixtures::version('doctors', $doctor));
    $hours = fn (): string => wp11b_raceHours($doctor, $second, $isExtra);
    $takeAway = function () use ($doctor, $main, $page): string {
        app(UpdateDoctorIdentity::class)->specialities($this->one, $doctor, [$main], $main, 'no certificate', $page);

        return 'taken away';
    };
    $seen = fn (): array => [
        'has it' => DB::table('doctor_specialities')->where('doctor_id', $doctor)->where('speciality_id', $second)->exists(),
        'is planned' => DB::table($isExtra ? 'schedule_exceptions' : 'schedule_templates')->where('doctor_id', $doctor)->where('speciality_id', $second)->exists(),
        'is on sale' => DB::table('slots')->where('doctor_id', $doctor)->where('speciality_id', $second)->where('status', 'open')->exists(),
    ];

    $answer = ReviewRaces::run($level, $hoursFirst ? $hours : $takeAway, $hoursFirst ? $takeAway : $hours, $seen);

    expect([$answer['waited'], $answer['value'], $answer['error']])->toBe([true, null, $hoursFirst ? 'speciality_in_plan' : 'not_own_speciality'])
        ->and(ReviewRaces::onFirst($seen))->toBe(['has it' => $hoursFirst, 'is planned' => $hoursFirst, 'is on sale' => $hoursFirst]);
})->with(ReviewRaces::LEVELS)->with(['the weekly plan' => false, 'extra hours' => true])->with(['the hours first' => true, 'taken away first' => false]);

it('a reviewer loses the right while the decision waits for the row: nothing is decided', function (string $level, string $act, string $how): void {
    $doctor = ReviewRaces::committed(fn (): string => $act === 'approve' ? wp11b_raceApplication() : wp11b_raceDoctor());
    $take = function () use ($doctor, $how): void {
        // Somebody holds the row (any save of the page), and the right goes in the same moment.
        DB::update('UPDATE doctors SET updated_at = updated_at WHERE id = ?::uuid', [$doctor]);
        $how === 'role'
            ? DB::table('user_roles')->where('user_id', $this->two->id)->update(['revoked_at' => '2027-01-15 06:00:00+00'])
            : DB::table('users')->where('id', $this->two->id)->update(['status' => 'locked']);
    };
    $decide = function () use ($doctor, $act): string {
        $act === 'approve' ? wp11b_raceDecide($this->two, $doctor) : wp11b_raceStatus($this->two, $doctor, 'suspend');

        return 'done';
    };

    $answer = ReviewRaces::run($level, $take, $decide, fn (): array => wp11b_raceState($doctor));

    expect($answer['waited'])->toBeTrue()
        ->and($answer['value'])->toBeNull()
        ->and((string) $answer['error'])->toStartWith(AuthorizationException::class)
        ->and(ReviewRaces::onFirst(fn (): array => wp11b_raceState($doctor)))->toBe($act === 'approve' ? ['under_review', false, 0, 0] : ['approved', true, 0, 1]);
})->with(ReviewRaces::LEVELS)->with(['approve', 'suspend'])->with(['the role' => 'role', 'the account' => 'account']);
