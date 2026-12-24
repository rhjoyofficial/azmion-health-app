<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Doctors\Actions\Application\SubmitApplication;
use App\Modules\Doctors\Actions\Review\ChangeDoctorPhone;
use App\Modules\Doctors\Actions\Review\DecideApplication;
use App\Modules\Doctors\Actions\Review\EraseDoctorApplication;
use App\Modules\Doctors\Actions\Review\SetDoctorStatus;
use App\Modules\Doctors\Actions\Roster\PublishShift;
use App\Modules\Doctors\Actions\Roster\SetDoctorDutyRoles;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Enums\RecoveryStep;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Support\CredentialChoice;
use App\Modules\Doctors\Support\DoctorConsentStatus;
use App\Modules\Doctors\Support\ErasureDay;
use App\Modules\Doctors\Support\RecoveryPairRule;
use App\Modules\Foundation\Support\SecondStepLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\RecoveryFixtures;
use Tests\Support\ReviewFixtures;
use Tests\Support\ReviewRaces;
use Tests\Support\RosterFixtures;

/*
 * The races of plan-WP-11 that need the Actions of more than one group (Round 3): 28 (approval against the duty roles and
 * against the number), 29 in its second order, 35 (a seat written without the calendar lock) and 40 over the real publish.
 * Two connections that commit, at READ COMMITTED and at REPEATABLE READ (ReviewRaces).
 */

beforeEach(function (): void {
    $marker = (string) Str::uuid7();
    usleep(2_000);
    TestClock::install('2027-01-15 06:00:00');
    $this->races = ReviewRaces::open($marker);
    FactorsFixtures::allowSettings();
    Queue::fake();
    [$this->reviewer, $this->admin] = ReviewRaces::committed(function (): array {
        DB::table('consent_documents')->insert(['id' => (string) Str::uuid7(), 'key' => DoctorConsentStatus::DOCUMENT_KEY, 'locale' => 'bn',
            'version' => (int) DB::table('consent_documents')->where('key', DoctorConsentStatus::DOCUMENT_KEY)->max('version') + 1, 'audience' => 'doctor',
            'purposes' => '{terms}', 'is_required' => true, 'title' => 'Race', 'body' => 'Race', 'status' => 'published', 'published_at' => '2027-01-01 00:00:00+00']);
        ReviewFixtures::templates('doctor.application_approved', 'security.doctor_approved', 'security.phone_changed', 'doctor.duty_roles_changed',
            'doctor.shift_published', 'doctor.shift_swap_closed');

        return [AccessFixtures::staff(['ML'], 'Reviewer'), AccessFixtures::staff(['ADM'], 'Admin')];
    });
});

afterEach(fn () => $this->races->close());

function wp11w12_approve(User $by, string $doctorId, string $page): string
{
    $doctor = Doctor::query()->findOrFail($doctorId);

    return app(DecideApplication::class)->handle($by, $doctorId, 'approve', ReviewFixtures::ticks(),
        array_map(CredentialChoice::from(...), ReviewFixtures::choices($doctor)), null, $page);
}

/** @return array{string, list<string>, int} the status, the live roles, the audit rows of a changed number */
function wp11w12_state(string $doctorId): array
{
    $row = DB::table('doctors')->where('id', $doctorId)->sole();

    return [$row->status, array_values(DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
        ->where('user_id', $row->user_id)->whereNull('revoked_at')->orderBy('code')->pluck('code')->all()),
        DB::table('audit_logs')->where('subject_id', $doctorId)->where('action', 'doctor.phone_changed')->count()];
}

it('race 28: an approval meets a save of the duty roles or of the number: one after the other, never a deadlock',
    function (string $level, string $other, bool $approveFirst, array $answers, array $ends): void {
        $doctor = ReviewRaces::committed(fn (): string => ReviewFixtures::application('under_review', ['id' => ReviewRaces::id()])->id);
        [$login, $page, $roles, $number] = ReviewRaces::onFirst(function () use ($doctor): array {
            $login = (string) DB::table('doctors')->where('id', $doctor)->value('user_id');

            return [$login, ReviewFixtures::version('doctors', $doctor), SetDoctorDutyRoles::version($login), RecoveryPairRule::version($doctor, RecoveryStep::Phone)];
        });
        $approve = fn (): string => wp11w12_approve($this->reviewer, $doctor, $page);
        $save = function () use ($other, $doctor, $roles, $number): string {
            auth()->setUser($this->admin);
            $other === 'roles'
                ? app(SetDoctorDutyRoles::class)->handle($this->admin, Doctor::query()->findOrFail($doctor), ['DUT'], $roles, 'race')
                : app(ChangeDoctorPhone::class)->handle($this->admin, $doctor, RecoveryFixtures::NEW, 'race', $number);

            return 'saved';
        };

        $answer = ReviewRaces::circle($level, fn () => app(SecondStepLock::class)->lockUser($login), $approveFirst ? $approve : $save, $approveFirst ? $save : $approve);

        expect($answer['waited'])->toBeTrue()
            ->and([$answer['first']['value'] ?? $answer['first']['error'], $answer['value'] ?? $answer['error']])->toBe($answers)
            ->and(ReviewRaces::onFirst(fn (): array => wp11w12_state($doctor)))->toBe($ends);
    })->with(ReviewRaces::LEVELS)->with([
        'approved, then the roles' => ['roles', true, ['approved', 'saved'], ['approved', ['DOC', 'DUT'], 0]],
        'the roles, then approved' => ['roles', false, ['not_approved', 'approved'], ['approved', ['DOC'], 0]],
        'approved, then the number' => ['number', true, ['approved', 'saved'], ['approved', ['DOC'], 1]],
        // The new number moved the row the reviewer had on the page: they look again before they decide.
        'the number, then approved' => ['number', false, ['saved', StaleWrite::CODE], ['under_review', [], 1]],
    ]);

it('race 29: an application that is sent again just after it was wiped is not there any more', function (string $level): void {
    [$doctor, $login] = ReviewRaces::committed(function (): array {
        $doctor = ReviewFixtures::application('rejected', ['id' => ReviewRaces::id()]);
        DB::table('doctor_status_history')->insert(['doctor_id' => $doctor->id, 'from_status' => 'under_review', 'to_status' => 'rejected',
            'changed_at' => '2026-01-01 06:00:00+00', 'changed_by' => $this->reviewer->id, 'reason' => 'not complete']);

        return [$doctor->id, $doctor->user];
    });
    $state = fn (): array => (array) DB::table('doctors')->where('id', $doctor)->selectRaw('status, full_name, erased_at IS NOT NULL AS gone, submitted_at')->first();
    $wipe = fn (): string => app(EraseDoctorApplication::class)->handle($doctor, fn (Doctor $now) => app(ErasureDay::class)->run($now, (string) Str::uuid7()))->value;

    $answer = ReviewRaces::run($level, $wipe, fn () => app(SubmitApplication::class)->handle($login, 1), $state);

    expect([$answer['waited'], $answer['error']])->toBe([true, 'not_found'])
        ->and(ReviewRaces::onFirst($state))->toMatchArray(['status' => 'rejected', 'full_name' => 'Erased applicant', 'gone' => true]);
})->with(ReviewRaces::LEVELS);

it('race 35: a seat written without the calendar lock meets the free times of that doctor: it waits, and no deadlock', function (string $level, bool $seatFirst): void {
    [$doctor, $shift] = ReviewRaces::committed(function (): array {
        $doctor = CalendarFixtures::doctor();
        CalendarFixtures::everyDay($doctor, '09:00', '11:00');
        app(ReconcileSlots::class)->handle($doctor);

        return [$doctor, CalendarFixtures::shift([], '2027-01-18 09:00', '2027-01-18 13:00')];
    });
    $seat = fn () => CalendarFixtures::seat($shift, $doctor);
    $times = function () use ($doctor): void {
        app(ReconcileSlots::class)->handle($doctor);
    };
    $seen = fn (): array => [
        DB::table('duty_shift_members')->where('duty_shift_id', $shift)->where('doctor_id', $doctor)->count(),
        DB::table('slots')->where('doctor_id', $doctor)->where('status', 'open')->whereBetween('starts_at', ['2027-01-18 03:00:00+00', '2027-01-18 06:59:59+00'])->count(),
    ];
    expect(ReviewRaces::onFirst($seen))->toBe([0, 4]);

    $answer = ReviewRaces::run($level, $seatFirst ? $seat : $times, $seatFirst ? $times : $seat, $seen);

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => null])
        // Whoever writes a seat without the lock leaves the times to the next run: that run takes them away.
        ->and(ReviewRaces::onFirst($seen))->toBe([1, $seatFirst ? 0 : 4]);
    ReviewRaces::committed($times);
    expect(ReviewRaces::onFirst($seen))->toBe([1, 0]);
})->with(ReviewRaces::LEVELS)->with(['the seat first' => true, 'the free times first' => false]);

it('race 40: a doctor is marked as left while the shift they supervise is published, by the real Actions', function (string $level, bool $publishFirst): void {
    [$boss, $duty, $shift] = ReviewRaces::committed(function (): array {
        $boss = RosterFixtures::doctor(['SUP'], 'Boss');
        $duty = RosterFixtures::doctor(['DUT'], 'Duty');

        return [$boss->id, $duty->id, RosterFixtures::draft($boss, [$duty], '2027-01-18 09:00', '2027-01-18 13:00')];
    });
    [$page, $version] = ReviewRaces::onFirst(fn (): array => [RosterFixtures::version($shift), ReviewFixtures::version('doctors', $boss)]);
    $publish = fn (): bool => app(PublishShift::class)->handle($this->admin, DutyShift::query()->findOrFail($shift->id), true, $page, 'race')->published_at !== null;
    $leave = function () use ($boss, $version): string {
        app(SetDoctorStatus::class)->handle($this->reviewer, $boss, 'mark_left', 'moved abroad', $version);

        return 'left';
    };
    $seen = fn (): array => [
        ...array_slice(wp11w12_state($boss), 0, 2),
        DB::table('duty_shift_members')->where('duty_shift_id', $shift->id)->orderBy('role')->pluck('doctor_id', 'role')->all(),
        DB::table('duty_shifts')->where('id', $shift->id)->value('published_at') !== null,
        DB::table('audit_logs')->whereIn('subject_id', [$boss, $shift->id])->whereIn('action', ['duty_shift.published', 'doctor.status_changed'])->pluck('action')->all(),
    ];

    $answer = ReviewRaces::run($level, $publishFirst ? $publish : $leave, $publishFirst ? $leave : $publish, $seen);

    expect([$answer['waited'], $answer['value'], $answer['error']])->toBe([true, null, $publishFirst ? 'supervises_shifts' : StaleWrite::CODE])
        ->and(ReviewRaces::onFirst($seen))->toBe($publishFirst
            ? ['approved', ['DOC', 'SUP'], ['duty_doctor' => $duty, 'supervisor' => $boss], true, ['duty_shift.published']]
            : ['left', [], ['duty_doctor' => $duty], false, ['doctor.status_changed']]);
})->with(ReviewRaces::LEVELS)->with(['the publish first' => true, 'left first' => false]);
