<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Jobs\ReconcileDoctorSlotsJob;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Payments\Actions\Fees\SetFee;
use App\Modules\Payments\Actions\Fees\WithdrawFutureFee;
use App\Modules\Payments\Contracts\FeeLookup;
use App\Modules\Payments\Models\FeeSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FeeFixtures;

/*
 * A price is a row with a start and an end (plan-WP-11 decisions 26 to 28; FR-PAY-08, BR-11: whole taka). The describe
 * "the state table" has one case per line of the table of decision 26. The clock stands at 15 January 2027, 12:00 in
 * Dhaka, after the real day: the database guard of a future row reads the real time.
 */

const FEEC_NOW = '2027-01-15 06:00:00.000000';
const FEEC_DAY = '2027-02-01';
const FEEC_DAY_START = '2027-01-31 18:00:00.000000';
const FEEC_BEGINNING = '2026-01-01 00:00:00.000000';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    Queue::fake();
    $this->admin = AccessFixtures::actor(['ADM']);
    $this->speciality = Speciality::factory()->create();
});

/** The database lets a future price go only while its day lies ahead of the real clock, so whoever withdraws one lives on the real day. @return string a day ahead, in Dhaka */
function feec_really_ahead(TestClock $clock, User $admin): string
{
    $clock->set(CarbonImmutable::createFromTimestampUTC(time()));
    AccessFixtures::signIn($admin);

    return $clock->now()->setTimezone('Asia/Dhaka')->addDays(10)->format('Y-m-d');
}

/** @param array<string, mixed> $with */
function feec_set(User $actor, string $specialityId, int $taka, array $with = []): FeeSchedule
{
    return app(SetFee::class)->handle(...[
        'actor' => $actor, 'specialityId' => $specialityId, 'bookingKind' => 'scheduled', 'mode' => 'video',
        'doctorId' => null, 'feeTaka' => $taka, 'startsOn' => null, 'reason' => 'New price list', ...$with,
    ]);
}

function feec_quote(string $doctorId, string $specialityId, string $at, string $mode = 'video', string $kind = 'scheduled'): ?int
{
    return app(FeeLookup::class)->for($doctorId, $specialityId, $kind, $mode, CarbonImmutable::parse($at, 'UTC'))?->feeTaka;
}

/** @return array<string, list<string>> the field messages of a refused input */
function feec_errors(Closure $call): array
{
    try {
        $call();
    } catch (ValidationException $e) {
        return $e->errors();
    }

    return [];
}

/** @return array{after: array<string, mixed>, before: array<string, mixed>, row: object} */
function feec_audit(string $action): array
{
    $rows = AccessFixtures::audits($action);
    expect($rows)->toHaveCount(1);

    return ['row' => $rows[0], 'before' => json_decode($rows[0]->before ?? '[]', true), 'after' => json_decode($rows[0]->after ?? '[]', true)];
}

describe('the state table', function (): void {
    it('first fee of a key: one open row from this instant', function (): void {
        $fee = feec_set($this->admin, $this->speciality->id, 700);
        $audit = feec_audit('fee_schedule.set');

        expect(FeeFixtures::chain($this->speciality->id))->toBe([[700, FEEC_NOW, null]])
            ->and($fee->created_by)->toBe($this->admin->id)
            ->and($audit['row']->subject_id)->toBe($fee->id)
            ->and($audit['row']->actor_user_id)->toBe($this->admin->id)
            ->and($audit['row']->reason)->toBe('New price list')
            ->and($audit['before'])->toBe([])
            ->and($audit['after'])->toMatchArray([
                'fee_taka' => 700, 'booking_kind' => 'scheduled', 'mode' => 'video', 'speciality_id' => $this->speciality->id,
            ]);
    });

    it('change now, or "today": the old row ends where the new one starts, and this morning still reads the old one', function (?string $startsOn): void {
        FeeFixtures::price($this->speciality->id, 500);
        feec_set($this->admin, $this->speciality->id, 700, ['startsOn' => $startsOn]);
        $audit = feec_audit('fee_schedule.set');

        expect(FeeFixtures::chain($this->speciality->id))->toBe([[500, FEEC_BEGINNING, FEEC_NOW], [700, FEEC_NOW, null]])
            ->and(feec_quote(fake()->uuid(), $this->speciality->id, '2027-01-15 05:59:59.999999'))->toBe(500)
            ->and(feec_quote(fake()->uuid(), $this->speciality->id, '2027-01-15 06:00:00'))->toBe(700)
            ->and($audit['before'])->toBe(['fee_taka' => 500])
            ->and($audit['after']['fee_taka'])->toBe(700);
    })->with(['no day' => [null], 'the day of today in Dhaka' => ['2027-01-15']]);

    it('change on a later day: it starts at the first minute of that day in Dhaka, and until then the old price is quoted', function (): void {
        FeeFixtures::price($this->speciality->id, 500);
        feec_set($this->admin, $this->speciality->id, 700, ['startsOn' => FEEC_DAY]);

        expect(FeeFixtures::chain($this->speciality->id))->toBe([[500, FEEC_BEGINNING, FEEC_DAY_START], [700, FEEC_DAY_START, null]])
            ->and(feec_quote(fake()->uuid(), $this->speciality->id, '2027-01-31 17:59:59'))->toBe(500)
            ->and(feec_quote(fake()->uuid(), $this->speciality->id, '2027-01-31 18:00:00'))->toBe(700)
            ->and(feec_audit('fee_schedule.set')['after']['valid_from'])->toStartWith('2027-01-31');
    });

    it('any change while a future row waits is refused and writes nothing', function (?string $startsOn): void {
        FeeFixtures::price($this->speciality->id, 500);
        feec_set($this->admin, $this->speciality->id, 700, ['startsOn' => FEEC_DAY]);
        $before = FeeFixtures::chain($this->speciality->id);

        expect(AccessFixtures::problem(fn () => feec_set($this->admin, $this->speciality->id, 800, ['startsOn' => $startsOn])))->toBe('future_fee_exists')
            ->and(FeeFixtures::chain($this->speciality->id))->toBe($before)
            ->and(AccessFixtures::audits('fee_schedule.set'))->toHaveCount(1);
    })->with(['now' => [null], 'a day before it' => ['2027-01-20'], 'the same day' => [FEEC_DAY], 'a day after it' => ['2027-03-01']]);

    it('a change at the very instant the price in force started is refused, and a moment later it goes', function (): void {
        feec_set($this->admin, $this->speciality->id, 4500);
        expect(AccessFixtures::problem(fn () => feec_set($this->admin, $this->speciality->id, 450)))->toBe('fee_just_changed')
            ->and(FeeFixtures::chain($this->speciality->id))->toBe([[4500, FEEC_NOW, null]]);

        $this->clock->advance('1 minute');
        feec_set($this->admin, $this->speciality->id, 450);
        expect(FeeFixtures::chain($this->speciality->id))->toBe([[4500, FEEC_NOW, '2027-01-15 06:01:00.000000'], [450, '2027-01-15 06:01:00.000000', null]]);
    });

    it('withdraw before its day: the row is gone and the price before it is open again', function (): void {
        $day = feec_really_ahead($this->clock, $this->admin);
        FeeFixtures::price($this->speciality->id, 500);
        $future = feec_set($this->admin, $this->speciality->id, 700, ['startsOn' => $day]);
        app(WithdrawFutureFee::class)->handle($this->admin, $future->id, 'Typed wrong');
        $audit = feec_audit('fee_schedule.future_withdrawn');

        expect(FeeFixtures::chain($this->speciality->id))->toBe([[500, FEEC_BEGINNING, null]])
            ->and($audit['row']->subject_id)->toBe($future->id)
            ->and($audit['row']->reason)->toBe('Typed wrong')
            ->and($audit['before']['fee_taka'])->toBe(700)
            ->and($audit['before']['valid_from'])->toStartWith(CarbonImmutable::parse($day)->subDay()->format('Y-m-d'));
    });

    it('withdraw a doctor\'s first own price before its day: the speciality price goes on', function (): void {
        $doctor = FeeFixtures::doctor(speciality: $this->speciality);
        $day = feec_really_ahead($this->clock, $this->admin);
        FeeFixtures::price($this->speciality->id, 500);
        $future = feec_set($this->admin, $this->speciality->id, 700, ['doctorId' => $doctor->id, 'startsOn' => $day]);
        app(WithdrawFutureFee::class)->handle($this->admin, $future->id, 'Typed wrong');

        expect(FeeFixtures::chain($this->speciality->id, $doctor->id))->toBe([])
            ->and(feec_quote($doctor->id, $this->speciality->id, "{$day} 00:00:00"))->toBe(500);
    });

    it('withdraw at or after its day is refused: the price is in force', function (string $now): void {
        FeeFixtures::price($this->speciality->id, 500);
        $future = feec_set($this->admin, $this->speciality->id, 700, ['startsOn' => FEEC_DAY]);
        $before = FeeFixtures::chain($this->speciality->id);
        $this->clock->set($now);
        AccessFixtures::signIn($this->admin);

        expect(AccessFixtures::problem(fn () => app(WithdrawFutureFee::class)->handle($this->admin, $future->id, 'Too late')))->toBe('fee_already_started')
            ->and(FeeFixtures::chain($this->speciality->id))->toBe($before)
            ->and(AccessFixtures::audits('fee_schedule.future_withdrawn'))->toBe([]);
    })->with(['its first instant' => ['2027-01-31 18:00:00'], 'a week later' => ['2027-02-08 00:00:00']]);
});

it('blocks only the same key while a price waits', function (): void {
    $doctor = FeeFixtures::doctor(speciality: $this->speciality);
    $other = FeeFixtures::doctor(speciality: $this->speciality);
    feec_set($this->admin, $this->speciality->id, 700, ['doctorId' => $doctor->id, 'startsOn' => FEEC_DAY]);

    foreach ([['doctorId' => $doctor->id, 'mode' => 'audio'], ['doctorId' => $doctor->id, 'bookingKind' => 'follow_up'], ['doctorId' => $other->id], []] as $key) {
        expect(AccessFixtures::problem(fn () => feec_set($this->admin, $this->speciality->id, 600, $key)))->toBeNull();
    }
    expect(feec_set($this->admin, Speciality::factory()->create()->id, 600)->fee_taka)->toBe(600);
});

it('takes the four kinds and two modes the price table has and nothing else', function (): void {
    foreach (['scheduled', 'instant', 'follow_up', 'report_followup'] as $kind) {
        foreach (['video', 'audio'] as $mode) {
            feec_set($this->admin, $this->speciality->id, 300, ['bookingKind' => $kind, 'mode' => $mode]);
        }
    }
    expect(DB::table('fee_schedules')->where('speciality_id', $this->speciality->id)->count())->toBe(8)
        ->and(array_keys(feec_errors(fn () => feec_set($this->admin, $this->speciality->id, 300, ['bookingKind' => 'referral']))))->toBe(['booking_kind'])
        ->and(array_keys(feec_errors(fn () => feec_set($this->admin, $this->speciality->id, 300, ['mode' => 'chat']))))->toBe(['mode']);
});

it('refuses a day in the past and one more than 366 days ahead', function (string $day, bool $ok): void {
    $errors = feec_errors(fn () => feec_set($this->admin, $this->speciality->id, 600, ['startsOn' => $day]));

    expect(array_keys($errors))->toBe($ok ? [] : ['starts_on'])
        ->and(DB::table('fee_schedules')->where('speciality_id', $this->speciality->id)->count())->toBe($ok ? 1 : 0);
})->with([
    'yesterday' => ['2027-01-14', false],
    '366 days ahead' => ['2028-01-16', true],
    '367 days ahead' => ['2028-01-17', false],
    'no day at all' => ['2027-02-30', false],
]);

describe('the bounds', function (): void {
    it('names the bound an amount breaks and takes both ends', function (int $taka, ?string $words, array $values): void {
        $errors = feec_errors(fn () => feec_set($this->admin, $this->speciality->id, $taka));

        expect($errors)->toBe($words === null ? [] : ['fee_taka' => [Words::get($words, $values)]])
            ->and($words === null || str_contains($errors['fee_taka'][0], $values['amount']))->toBeTrue()
            ->and(DB::table('fee_schedules')->where('speciality_id', $this->speciality->id)->count())->toBe($words === null ? 1 : 0);
    })->with([
        'under' => [49, 'fees.error.fee_too_low', ['amount' => '50৳']],
        'the smallest' => [50, null, []],
        'the largest' => [5000, null, []],
        'over' => [5001, 'fees.error.fee_too_high', ['amount' => '5,000৳']],
        'less than nothing' => [-500, 'fees.error.fee_too_low', ['amount' => '50৳']],
    ]);

    it('follows the settings', function (): void {
        app(SettingsService::class)->asSystem()->set('payments.fee.max_taka', 900, SettingScope::global(), 'Lower ceiling');
        expect(array_keys(feec_errors(fn () => feec_set($this->admin, $this->speciality->id, 901))))->toBe(['fee_taka'])
            ->and(feec_errors(fn () => feec_set($this->admin, $this->speciality->id, 900)))->toBe([]);
    });
});

describe('a doctor\'s own price', function (): void {
    it('needs an approved doctor', function (string $status): void {
        $doctor = FeeFixtures::doctor($status, $this->speciality);

        expect(AccessFixtures::problem(fn () => feec_set($this->admin, $this->speciality->id, 600, ['doctorId' => $doctor->id])))->toBe('doctor_not_approved')
            ->and(FeeFixtures::chain($this->speciality->id, $doctor->id))->toBe([]);
    })->with(['draft', 'applied', 'under_review', 'changes_requested', 'rejected', 'suspended', 'left']);

    it('is for one of the doctor\'s specialities, the primary or another', function (): void {
        $doctor = FeeFixtures::doctor(speciality: $this->speciality);
        FeeFixtures::practises($doctor, $second = Speciality::factory()->create());

        expect(AccessFixtures::problem(fn () => feec_set($this->admin, $second->id, 600, ['doctorId' => $doctor->id])))->toBeNull()
            ->and(array_keys(feec_errors(fn () => feec_set($this->admin, Speciality::factory()->create()->id, 600, ['doctorId' => $doctor->id]))))->toBe(['speciality_id']);
    });

    it('is never set or withdrawn by the doctor themself through a staff login', function (): void {
        $login = User::factory()->kind('doctor')->sample()->withPhone($this->admin->phone_enc)->create();
        $doctor = FeeFixtures::doctor(speciality: $this->speciality, login: $login);
        $future = FeeFixtures::price($this->speciality->id, 700, $doctor->id, FEEC_DAY_START.'+00');

        expect(AccessFixtures::problem(fn () => feec_set($this->admin, $this->speciality->id, 900, ['doctorId' => $doctor->id, 'mode' => 'audio'])))->toBe('own_record')
            ->and(AccessFixtures::problem(fn () => app(WithdrawFutureFee::class)->handle($this->admin, $future->id, 'Mine')))->toBe('own_record')
            ->and(DB::table('fee_schedules')->where('doctor_id', $doctor->id)->count())->toBe(1)
            ->and(AccessFixtures::audits('fee_schedule.set'))->toBe([]);
    });
});

it('asks for a fresh step-up by itself, not only on the route', function (): void {
    $future = FeeFixtures::price($this->speciality->id, 700, from: FEEC_DAY_START.'+00');
    AccessFixtures::signIn($this->admin, stepUp: false);

    expect(AccessFixtures::problem(fn () => feec_set($this->admin, $this->speciality->id, 600, ['mode' => 'audio'])))->toBe('step_up_required')
        ->and(AccessFixtures::problem(fn () => app(WithdrawFutureFee::class)->handle($this->admin, $future->id, 'Typed wrong')))->toBe('step_up_required')
        ->and(DB::table('fee_schedules')->where('speciality_id', $this->speciality->id)->count())->toBe(1);
});

it('never rewrites what a price was: after three changes every moment still has its own price', function (): void {
    foreach ([400, 500, 600] as $taka) {
        AccessFixtures::signIn($this->admin); // the PIN of an hour ago is not fresh any more
        feec_set($this->admin, $this->speciality->id, $taka);
        $this->clock->advance('1 hour');
    }

    expect(FeeFixtures::isUnbroken(FeeFixtures::chain($this->speciality->id)))->toBeTrue()
        ->and(array_map(fn (string $at): ?int => feec_quote(fake()->uuid(), $this->speciality->id, $at),
            ['2027-01-15 05:59:59', '2027-01-15 06:30:00', '2027-01-15 07:30:00', '2027-01-15 09:00:00']))->toBe([null, 400, 500, 600])
        ->and(DB::table('fee_schedules')->where('speciality_id', $this->speciality->id)->where('fee_taka', 400)->value('created_at'))->not->toBeNull();
});

describe('the quote (decision 27)', function (): void {
    it('is the doctor\'s own price, else the speciality\'s, else none', function (): void {
        $doctor = FeeFixtures::doctor(speciality: $this->speciality);
        $common = FeeFixtures::price($this->speciality->id, 500);
        $own = FeeFixtures::price($this->speciality->id, 900, $doctor->id, '2027-01-10 00:00:00+00', ['valid_to' => '2027-01-20 00:00:00+00']);
        $ask = fn (string $at, string $mode = 'video') => app(FeeLookup::class)->for($doctor->id, $this->speciality->id, 'scheduled', $mode, CarbonImmutable::parse($at, 'UTC'));

        expect($ask('2027-01-09')?->feeScheduleId)->toBe($common->id)
            ->and([$ask('2027-01-15')?->feeScheduleId, $ask('2027-01-15')?->feeTaka])->toBe([$own->id, 900])
            ->and($ask('2027-01-20')?->feeScheduleId)->toBe($common->id)
            ->and($ask('2025-12-31'))->toBeNull()
            ->and($ask('2027-01-15', 'audio'))->toBeNull()
            ->and(feec_quote(FeeFixtures::doctor()->id, $this->speciality->id, '2027-01-15'))->toBe(500);
    });

    it('carries the platform share of the row, else of the doctor, the speciality, the product', function (): void {
        $doctor = FeeFixtures::doctor(speciality: $this->speciality);
        FeeFixtures::price($this->speciality->id, 500);
        $settings = app(SettingsService::class)->asSystem();
        $share = function () use ($doctor): ?int {
            $this->clock->advance('1 second');

            return app(FeeLookup::class)->for($doctor->id, $this->speciality->id, 'scheduled', 'video', $this->clock->now())?->platformFeeBp;
        };

        $found = [$share()];
        $settings->set('payments.platform_fee_bp', 1500, SettingScope::speciality($this->speciality->id), 'Pilot');
        $found[] = $share();
        $settings->set('payments.platform_fee_bp', 1000, SettingScope::doctor($doctor->id), 'Pilot');
        $found[] = $share();
        FeeFixtures::price($this->speciality->id, 900, $doctor->id, '2027-01-14 00:00:00+00', ['platform_fee_bp' => 0]);
        $found[] = $share();

        expect($found)->toBe([2000, 1500, 1000, 0]);
    });

    it('does not guess the price of a kind the table does not know', function (): void {
        FeeFixtures::price($this->speciality->id, 500);
        expect(fn () => feec_quote(fake()->uuid(), $this->speciality->id, FEEC_NOW, kind: 'referral'))->toThrow(InvalidArgumentException::class);
    });
});

describe('free times follow the first price', function (): void {
    it('of a speciality: every approved doctor who has it on the profile, in the plan or in extra hours', function (): void {
        $linked = FeeFixtures::doctor(speciality: $this->speciality);
        CalendarFixtures::block(($inPlan = FeeFixtures::doctor())->id, 7, '09:00', '10:00', values: ['speciality_id' => $this->speciality->id]);
        CalendarFixtures::exception(($inExtra = FeeFixtures::doctor())->id, 'extra_hours', '2027-01-20 09:00', '2027-01-20 10:00', ['speciality_id' => $this->speciality->id]);
        FeeFixtures::doctor();
        FeeFixtures::doctor('suspended', $this->speciality);

        feec_set($this->admin, $this->speciality->id, 600);
        $asked = Queue::pushed(ReconcileDoctorSlotsJob::class)->map(fn (ReconcileDoctorSlotsJob $job): string => $job->doctorId)->all();
        expect($asked)->toEqualCanonicalizing([$linked->id, $inPlan->id, $inExtra->id]);

        // Changed, not first: nobody's times move.
        $this->clock->advance('1 minute');
        feec_set($this->admin, $this->speciality->id, 700);
        Queue::assertPushed(ReconcileDoctorSlotsJob::class, 3);
    });

    it('of a doctor: that doctor only; a price that starts later moves nothing today', function (): void {
        $doctor = FeeFixtures::doctor(speciality: $this->speciality);
        FeeFixtures::doctor(speciality: $this->speciality);
        feec_set($this->admin, $this->speciality->id, 600, ['doctorId' => $doctor->id, 'startsOn' => FEEC_DAY]);
        Queue::assertNothingPushed();
        feec_set($this->admin, $this->speciality->id, 600, ['doctorId' => $doctor->id, 'mode' => 'audio']);

        expect(Queue::pushed(ReconcileDoctorSlotsJob::class)->map(fn (ReconcileDoctorSlotsJob $job): string => $job->doctorId)->all())->toBe([$doctor->id]);
    });

    it('that starts on a later day: the night run of that day makes the times, and none before it', function (): void {
        CalendarFixtures::everyDay($doctor = CalendarFixtures::doctor(priced: false), '09:00', '10:00');
        feec_set($this->admin, CalendarFixtures::primary($doctor), 600, ['startsOn' => FEEC_DAY]);
        // What GenerateSlotsJob (01:00 in Dhaka, decision 37) queues for every approved doctor.
        $night = function (string $wallClock) use ($doctor): void {
            $this->clock->set(CarbonImmutable::parse($wallClock, 'Asia/Dhaka'));
            (new ReconcileDoctorSlotsJob($doctor))->handle(app(ReconcileSlots::class));
        };

        $night('2027-01-31 01:00');
        expect(CalendarFixtures::starts($doctor))->toBe([]);
        $night(FEEC_DAY.' 01:00');
        expect(CalendarFixtures::starts($doctor, FEEC_DAY))->toBe(['09:00', '09:30'])
            ->and(CalendarFixtures::starts($doctor, '2027-03-03'))->toBe(['09:00', '09:30'])
            ->and(DB::table('slots')->where('doctor_id', $doctor)->pluck('modes')->unique()->all())->toBe(['{video}']);
    });
});

it('answers 404 for a speciality, a doctor or a price that is not there', function (Closure $call): void {
    expect(fn () => $call($this->admin, $this->speciality->id))->toThrow(ModelNotFoundException::class);
})->with([
    'speciality' => [fn (User $admin): mixed => feec_set($admin, (string) Str::uuid7(), 600)],
    'doctor' => [fn (User $admin, string $specialityId): mixed => feec_set($admin, $specialityId, 600, ['doctorId' => (string) Str::uuid7()])],
    'an erased application' => [function (User $admin, string $specialityId): void {
        $doctor = Doctor::factory()->create(['status' => 'draft', 'is_bookable' => false]);
        DB::table('doctors')->where('id', $doctor->id)->update(['erased_at' => '2027-01-15 05:00:00+00']);
        feec_set($admin, $specialityId, 600, ['doctorId' => $doctor->id]);
    }],
    'price' => [fn (User $admin): mixed => app(WithdrawFutureFee::class)->handle($admin, (string) Str::uuid7(), 'Gone')],
]);
