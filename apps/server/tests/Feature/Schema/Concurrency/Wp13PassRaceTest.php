<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountPermissions;
use App\Modules\Booking\Models\Booking;
use App\Modules\Payments\Actions\Checkout\StartPayment;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Contracts\PassMoney;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\Postings;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PassStandIn;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RacePair;

/*
 * The races of a pass and of a due that is paid alone (plan-WP-13 "Lock order", M10 and M18, and the offers of decision 32): two
 * connections that commit, at READ COMMITTED and at REPEATABLE READ. A consult of 500 is paid; the dearer doctor costs 700.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    // As in Wp13MoneyRaceTest: this database holds no roles.
    app()->bind(PermissionLookup::class, fn (): PermissionLookup => new class implements PermissionLookup
    {
        public function permissionsFor(User $user): array
        {
            return [AccountPermissions::ACTING_FOR];
        }
    });
    $this->passes = PassStandIn::bind();
    $this->pair = new RacePair;
    [$this->user, $this->personId, $this->doctor, $this->booking] = $this->pair->committed(function (): array {
        BookingFixtures::shop();
        Pay::books();
        [$user, $person] = BookingFixtures::patient();
        $doctor = CalendarFixtures::doctor();

        return [$user, $person->id, $doctor, Pay::booked($user, $person->id, BookingFixtures::slot($doctor, '2027-01-17 09:00'))];
    });
    $this->buy = function (Booking $booking): void {
        $id = (string) $this->pair->on(fn (): ?string => Pay::start($this->user, $booking->id)->paymentId);
        $this->pair->on(fn () => Pay::press($id));
        $this->pair->on(fn () => Pay::check($id));
    };
    ($this->buy)($this->booking);
    $this->pass = fn (int $newTaka, ?Booking $booking = null): string => $this->pair->committed(fn (): string => PassStandIn::pass($booking ?? $this->booking, $newTaka));
    /** They are at the bank for the difference and have pressed "pay". */
    $this->atTheBank = fn (string $passId): string => $this->pair->on(function () use ($passId): string {
        $id = (string) app(PassMoney::class)->pay($passId, $this->user, false, 200)->paymentId;
        Pay::press($id);

        return $id;
    });
    $this->yes = fn (string $passId): Closure => fn (): ?string => $this->passes->yesAndOwe($passId, $this->user);
    $this->settle = static fn (string $paymentId): Closure => static fn (): string => trim(Pay::check($paymentId)->status.' '.Payment::query()->findOrFail($paymentId)->unused_reason);
    $this->payAlone = fn (string $dueId): Closure => fn (): ?string => app(StartPayment::class)->handle($this->user, 'fee_difference', $dueId, false, 200)->paymentId;
    $this->books = fn (): array => $this->pair->on(static fn (): array => Pay::balances());
    $this->liveShares = fn (): int => $this->pair->on(fn (): int => DoctorEarning::query()->where('booking_id', $this->booking->id)->whereNull('ended_at')->count());
});

afterEach(function (): void {
    $this->pair->on(fn () => DB::table('ledger_balances')->delete());
    $this->pair->down();
});

it('two offers are answered at one moment, and one wallet has money for one of them: the other is a due', function (string $level): void {
    $other = $this->pair->committed(function (): Booking {
        $child = BookingFixtures::child(Person::query()->findOrFail($this->personId));

        return Pay::booked($this->user, $child->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
    });
    ($this->buy)($other);
    $this->pair->committed(fn () => Pay::wallet($this->user->id, 200));
    [$one, $two] = [($this->pass)(700), ($this->pass)(700, $other)];

    $answer = $this->pair->raceThenAgain($level, ($this->yes)($one), ($this->yes)($two));

    expect($answer)->toBe(['waited' => true, 'value' => 'due', 'error' => null])
        ->and($this->pair->on(fn (): ?string => $this->passes->settlement($one)))->toBe('wallet')
        ->and(($this->books)())->toBe([1000 => 200, 1100 => 1000, 1200 => 200, 2100 => 1120, 4110 => 280]);
})->with(RacePair::LEVELS);

it('two offers of one person at one moment do not pass the highest sum a person may owe', function (string $level): void {
    $other = $this->pair->committed(function (): Booking {
        Pay::set('dues.max_open_taka', 300);

        return Pay::booked($this->user, $this->personId, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
    });
    ($this->buy)($other);

    $answer = $this->pair->raceThenAgain($level, ($this->yes)(($this->pass)(700)), ($this->yes)(($this->pass)(700, $other)));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'due_not_allowed'])
        ->and($this->pair->on(static fn (): int => (int) PatientDue::query()->sum('owed_taka')))->toBe(200);
})->with(RacePair::LEVELS);

it('two caregivers answer two offers of one person at one moment: only the row of the person keeps the highest sum', function (string $level): void {
    // Different logins, doctors, slots and bookings. The limit is just enough for one of the two.
    [$other, $karim, $salma] = $this->pair->committed(function (): array {
        Pay::set('dues.max_open_taka', 200);
        $person = Person::query()->findOrFail($this->personId);

        return [Pay::booked($this->user, $this->personId, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-18 09:00')),
            BookingFixtures::caregiver($person, ['payments']), BookingFixtures::caregiver($person, ['payments'])];
    });
    ($this->buy)($other);
    [$one, $two] = [($this->pass)(700), ($this->pass)(700, $other)];

    $answer = $this->pair->raceThenAgain($level, fn (): ?string => $this->passes->yesAndOwe($one, $karim), fn (): ?string => $this->passes->yesAndOwe($two, $salma));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'due_not_allowed'])
        ->and($this->pair->on(static fn (): array => PatientDue::query()->get(['payer_user_id', 'owed_taka'])->map->getAttributes()->all()))->toBe([['payer_user_id' => $karim->id, 'owed_taka' => 200]])
        // The no took everything back with it: the booking has not moved.
        ->and($this->pair->on(static fn (): array => [$other->refresh()->fee_taka, app(PassStandIn::class)->settlement($two)]))->toBe([500, null]);
})->with(RacePair::LEVELS);

it('one offer is answered twice at one moment: it is settled once', function (string $level): void {
    $passId = ($this->pass)(700);
    $answer = $this->pair->raceThenAgain($level, ($this->yes)($passId), ($this->yes)($passId));
    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'offer_over'])->and(($this->liveShares)())->toBe(1)
        ->and(($this->books)())->toBe([1100 => 500, 1200 => 200, 2100 => 560, 4110 => 140]);
})->with(RacePair::LEVELS);

it('the money comes while they choose the due: one of the two settles it, and no taka is lost', function (string $level, bool $moneyFirst): void {
    $passId = ($this->pass)(700);
    $paymentId = ($this->atTheBank)($passId);

    $answer = $moneyFirst ? $this->pair->raceThenAgain($level, ($this->settle)($paymentId), ($this->yes)($passId))
        : $this->pair->raceThenAgain($level, ($this->yes)($passId), ($this->settle)($paymentId));

    expect($answer)->toBe($moneyFirst ? ['waited' => true, 'value' => null, 'error' => 'offer_over'] : ['waited' => true, 'value' => 'paid too_late', 'error' => null])
        ->and(($this->liveShares)())->toBe(1)
        ->and(($this->books)())->toBe($moneyFirst ? [1100 => 700, 2100 => 560, 4110 => 140] : [1100 => 700, 1200 => 200, 2100 => 560, 2210 => 200, 4110 => 140]);
})->with(RacePair::LEVELS)->with(['the money first' => true, 'the due first' => false]);

it('the offer ends while its money comes: the pass stands, or the difference goes back alone', function (string $level, bool $moneyFirst): void {
    $passId = ($this->pass)(700);
    $paymentId = ($this->atTheBank)($passId);
    $ends = fn (): bool => $this->passes->lapse($passId);

    $answer = $moneyFirst ? $this->pair->raceThenAgain($level, ($this->settle)($paymentId), $ends) : $this->pair->raceThenAgain($level, $ends, ($this->settle)($paymentId));

    expect($answer)->toBe(['waited' => true, 'value' => $moneyFirst ? false : 'paid too_late', 'error' => null])->and(($this->liveShares)())->toBe(1)
        ->and(($this->books)())->toBe($moneyFirst ? [1100 => 700, 2100 => 560, 4110 => 140] : [1100 => 700, 2100 => 400, 2210 => 200, 4110 => 100]);
})->with(RacePair::LEVELS)->with(['the money first' => true, 'the end first' => false]);

it('the booking is cancelled while the money of its pass comes: a cancelled consult goes to nobody, and the difference goes back alone', function (string $level): void {
    $passId = $this->pair->committed(function (): string {
        $dearer = CalendarFixtures::doctor();
        $slotId = BookingFixtures::slot($dearer, '2027-01-17 09:00');
        DB::table('slots')->where('id', $slotId)->update(['status' => 'held', 'hold_expires_at' => $this->clock->now()->addMinutes(30)]);

        return PassStandIn::pass($this->booking, 700, $dearer, $slotId);
    });
    $paymentId = ($this->atTheBank)($passId);

    $answer = $this->pair->raceThenAgain($level, fn () => MyBookingFixtures::cancel($this->user, $this->booking->id, 10000), ($this->settle)($paymentId));

    expect($answer)->toBe(['waited' => true, 'value' => 'paid too_late', 'error' => null])
        ->and($this->pair->on(fn (): array => array_values((array) DB::table('bookings')->where('id', $this->booking->id)->first(['status', 'fee_taka']))))->toBe(['cancelled', 500])
        ->and(($this->books)())->toBe([1100 => 700, 2100 => 400, 2210 => 200, 4110 => 100]);
})->with(RacePair::LEVELS);

it('the share is released between the question whether the pass is open and its entry: the difference goes back alone, once', function (string $level): void {
    $passId = ($this->pass)(700);
    $paymentId = ($this->atTheBank)($passId);
    config(['database.connections.race_pair_release' => config('database.connections.race_pair_first')]);
    $release = static function (): void {
        $was = DB::getDefaultConnection();
        DB::setDefaultConnection('race_pair_release');
        try {
            DB::transaction(static function (): void {
                $share = DoctorEarning::query()->sole();
                DB::table('doctor_earnings')->where('id', $share->id)
                    ->update(['released_at' => '2027-01-15 06:00:00+00', 'released_entry_id' => app(Postings::class)->earningsReleased($share->id, $share->doctor_id, 400)]);
            });
        } finally {
            DB::setDefaultConnection($was);
        }
    };
    // The booking has moved in this transaction, so the answer "open" was given already; the entry is still to come.
    $isReleased = false;
    DB::listen(static function (QueryExecuted $query) use (&$isReleased, $release): void {
        if (! $isReleased && str_contains($query->sql, 'update "bookings" set "fee_taka"')) {
            $isReleased = true;
            $release();
        }
    });
    $settles = fn (): array => $this->pair->on(function () use ($level, $paymentId): array {
        DB::statement("SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL {$level}");

        return RacePair::outcome(($this->settle)($paymentId));
    });

    $first = $settles();
    $afterFirst = $this->pair->on(fn (): array => [Payment::query()->findOrFail($paymentId)->paid_at !== null, (int) DB::table('bookings')->where('id', $this->booking->id)->value('fee_taka')]);
    $second = $settles();
    $third = $settles();
    DB::purge('race_pair_release');

    // At REPEATABLE READ the database itself makes the transaction begin again, so the first try has the answer already.
    expect($isReleased)->toBeTrue()
        ->and($first)->toBe($level === 'REPEATABLE READ' ? ['value' => 'paid too_late', 'error' => null] : ['value' => null, 'error' => 'share_released'])
        ->and($afterFirst)->toBe([$level === 'REPEATABLE READ', 500])
        ->and($second)->toBe(['value' => 'paid too_late', 'error' => null])->and($third)->toBe($second)
        ->and($this->pair->on(static fn (): array => Pay::refunds()))->toBe([['hold_expired_paid', 'approved', 200, 0, 200]])->and(($this->liveShares)())->toBe(1)
        ->and($this->pair->on(static fn (): array => DB::table('booking_interventions')->pluck('patient_decision')->all()))->toBe(['pending'])
        ->and(($this->books)())->toBe([1100 => 700, 2110 => 400, 2210 => 200, 4110 => 100]);
})->with(RacePair::LEVELS);

it('a cheaper doctor comes while the due of the booking goes to the bank: the due is netted, or the pass waits', function (string $level, bool $payFirst): void {
    $this->pair->committed(fn () => $this->passes->yesAndOwe(PassStandIn::pass($this->booking, 700), $this->user));
    $dueId = $this->pair->on(static fn (): string => PatientDue::query()->sole()->id);
    $passId = ($this->pass)(400);
    $before = ($this->books)();
    $handOver = fn (): ?string => $this->passes->handOver($passId);

    $answer = $payFirst ? $this->pair->raceThenAgain($level, ($this->payAlone)($dueId), $handOver) : $this->pair->raceThenAgain($level, $handOver, ($this->payAlone)($dueId));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => $payFirst ? 'due_in_basket' : 'nothing_to_pay'])
        ->and(($this->books)())->toBe($payFirst ? $before : [1100 => 500, 2100 => 320, 2200 => 100, 4110 => 80]);
})->with(RacePair::LEVELS)->with(['the bank first' => true, 'the doctor first' => false]);

it('M10: a due is paid alone while a new booking takes it along: one of them has it', function (string $level, bool $aloneFirst): void {
    [$dueId, $other] = $this->pair->committed(fn (): array => [Pay::due($this->booking, 200)->id,
        Pay::booked($this->user, $this->personId, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'))]);
    $withBooking = fn (): ?string => Pay::start($this->user, $other->id, shown: 700)->paymentId;

    $answer = $aloneFirst ? $this->pair->raceThenAgain($level, ($this->payAlone)($dueId), $withBooking) : $this->pair->raceThenAgain($level, $withBooking, ($this->payAlone)($dueId));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'due_in_other_payment'])
        ->and($this->pair->on(static fn (): int => Payment::query()->where('status', 'pending')->count()))->toBe(1);
})->with(RacePair::LEVELS)->with(['alone first' => true, 'the booking first' => false]);

it('M18: the debt of a cancelled booking is settled while its due goes to the bank: the due is netted, or the debt waits', function (string $level, bool $payFirst): void {
    $this->pair->committed(fn () => $this->passes->yesAndOwe(PassStandIn::pass($this->booking, 700), $this->user));
    $dueId = $this->pair->on(static fn (): string => PatientDue::query()->sole()->id);
    $this->pair->on(fn () => MyBookingFixtures::cancel($this->user, $this->booking->id, 10000));
    $settles = function (): bool {
        app()->forgetScopedInstances();

        return app(SettleBookingDebts::class)->handle($this->booking->id);
    };

    $answer = $payFirst ? $this->pair->raceThenAgain($level, ($this->payAlone)($dueId), $settles) : $this->pair->raceThenAgain($level, $settles, ($this->payAlone)($dueId));

    expect($answer)->toBe($payFirst ? ['waited' => true, 'value' => false, 'error' => null] : ['waited' => true, 'value' => null, 'error' => 'nothing_to_pay'])
        ->and(($this->books)())->toBe($payFirst ? [1100 => 500, 1200 => 200, 2100 => 560, 4110 => 140] : [1100 => 500, 2210 => 500]);
})->with(RacePair::LEVELS)->with(['the bank first' => true, 'the debt first' => false]);
