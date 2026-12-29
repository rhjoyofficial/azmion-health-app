<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountPermissions;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Jobs\ReleaseUnpaidBookingsJob;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingPurpose;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Doctors\Support\SlotDesk;
use App\Modules\Payments\Actions\Checkout\LetGoOfBasket;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\MoneyRights;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\Postings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RacePair;

/*
 * The races of paying and paying back (plan-WP-13, "Lock order", M1 to M7 and M17, and the two decisions of the lead, N11 and N13):
 * two connections that commit, at READ COMMITTED and at REPEATABLE READ. Whoever wins, no taka is lost and none is given twice.
 * M8 (two workers send one refund) stands with SendRefund.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    // Who may act for a family is not what is raced, and this database holds no roles: the key is given here.
    app()->bind(PermissionLookup::class, fn (): PermissionLookup => new class implements PermissionLookup
    {
        public function permissionsFor(User $user): array
        {
            return [AccountPermissions::ACTING_FOR];
        }
    });
    $this->pair = new RacePair;
    [$this->user, $this->personId, $this->doctor, $this->slot, $this->booking] = $this->pair->committed(function (): array {
        BookingFixtures::shop();
        Pay::books();
        [$user, $person] = BookingFixtures::patient();
        $doctor = CalendarFixtures::doctor();
        $slot = BookingFixtures::slot($doctor, '2027-01-17 09:00');

        return [$user, $person->id, $doctor, $slot, Pay::booked($user, $person->id, $slot)];
    });
    $this->start = fn (Booking $booking, bool $useWallet = false, int $shown = 500, ?User $user = null): string => (string) $this->pair->on(
        fn (): ?string => Pay::start($user ?? $this->user, $booking->id, $useWallet, $shown)->paymentId);
    $this->press = fn (string $paymentId, PracticeButton $button = PracticeButton::Paid) => $this->pair->on(fn () => Pay::press($paymentId, $button));
    $this->settle = static fn (string $paymentId): Closure => static fn (): string => Pay::check($paymentId)->status;
    /** [status and why unused of each payment, the booking, the books] */
    $this->end = fn (): array => $this->pair->on(fn (): array => [
        Payment::query()->orderBy('id')->get(['status', 'unused_reason'])->map(static fn (Payment $one): string => trim("{$one->status} {$one->unused_reason}"))->all(),
        DB::table('bookings')->where('id', $this->booking->id)->value('status'), Pay::balances(),
    ]);
});

afterEach(function (): void {
    $this->pair->on(fn () => DB::table('ledger_balances')->delete());
    $this->pair->down();
});

it('M1: the notice and the waiting page settle one payment: one entry, one consult', function (string $level): void {
    $id = ($this->start)($this->booking);
    ($this->press)($id);

    $answer = $this->pair->raceThenAgain($level, ($this->settle)($id), ($this->settle)($id));

    expect($answer)->toBe(['waited' => true, 'value' => 'paid', 'error' => null])
        ->and(($this->end)())->toBe([['paid'], 'confirmed', [1100 => 500, 2100 => 400, 4110 => 100]]);
})->with(RacePair::LEVELS);

it('M2: two payments of one basket: one buys, the other goes back', function (string $level): void {
    $first = ($this->start)($this->booking);
    ($this->press)($first, PracticeButton::Failed);
    $this->pair->on(($this->settle)($first));
    $second = ($this->start)($this->booking);
    ($this->press)($first);
    ($this->press)($second);

    $answer = $this->pair->raceThenAgain($level, ($this->settle)($second), ($this->settle)($first));

    expect($answer)->toBe(['waited' => true, 'value' => 'paid', 'error' => null])
        ->and(($this->end)())->toBe([['paid paid_twice', 'paid'], 'confirmed', [1100 => 1000, 2100 => 400, 2210 => 500, 4110 => 100]])
        ->and($this->pair->on(fn (): array => Pay::refunds()))->toBe([['paid_twice', 'approved', 500, 0, 500]]);
})->with(RacePair::LEVELS);

it('a tap on "pay" while the bank calls the first payment risky: refused, or it stands before the money is held', function (string $level, bool $moneyFirst): void {
    $first = ($this->start)($this->booking);
    ($this->press)($first, PracticeButton::Risky);
    // Another sum by the wallet, so the tap would open a payment of its own.
    $this->pair->committed(fn () => Pay::wallet($this->user->id, 120));
    $tap = fn (): string => Pay::start($this->user, $this->booking->id, true, 380)->paymentId === null ? 'paid' : 'a new one';

    $answer = $moneyFirst ? $this->pair->raceThenAgain($level, ($this->settle)($first), $tap) : $this->pair->raceThenAgain($level, $tap, ($this->settle)($first));

    expect($answer)->toBe($moneyFirst ? ['waited' => true, 'value' => null, 'error' => 'being_checked'] : ['waited' => true, 'value' => 'on_hold', 'error' => null])
        ->and(($this->end)()[0])->toBe($moneyFirst ? ['on_hold'] : ['on_hold', 'pending'])->and(($this->end)()[1])->toBe('pending_payment');
})->with(RacePair::LEVELS)->with(['the money first' => true, 'the tap first' => false]);

it('M3: the money comes while the kept time ends: the consult is theirs, and the wallet part is used once', function (string $level, bool $moneyFirst): void {
    $this->pair->committed(fn () => Pay::wallet($this->user->id, 120));
    $id = ($this->start)($this->booking, true, 380);
    ($this->press)($id);
    $basketId = $this->pair->on(fn (): string => Payment::query()->findOrFail($id)->checkout_id);
    $this->clock->set($this->booking->pay_by->addSecond());
    $ends = function () use ($basketId): string {
        app()->forgetScopedInstances();
        app()->call([new ReleaseUnpaidBookingsJob, 'handle']);

        return app(LetGoOfBasket::class)->handle($basketId) ? 'let go' : 'kept';
    };

    $answer = $moneyFirst ? $this->pair->raceThenAgain($level, ($this->settle)($id), $ends) : $this->pair->raceThenAgain($level, $ends, ($this->settle)($id));

    expect($answer['error'])->toBeNull()->and($answer['value'])->toBe($moneyFirst ? 'kept' : 'paid')
        ->and(($this->end)())->toBe([['paid'], 'confirmed', [1000 => 120, 1100 => 380, 2100 => 400, 4110 => 100]]);
})->with(RacePair::LEVELS)->with(['the money first' => true, 'the end first' => false]);

it('M3, the sweep alone: it holds nothing but the basket, and a basket whose money comes at that moment stays paid', function (string $level): void {
    $id = ($this->start)($this->booking);
    ($this->press)($id);
    $basketId = $this->pair->on(fn (): string => Payment::query()->findOrFail($id)->checkout_id);
    $this->clock->set($this->booking->pay_by->addSecond());

    $answer = $this->pair->raceThenAgain($level, ($this->settle)($id), fn (): bool => app(LetGoOfBasket::class)->handle($basketId));

    expect($answer)->toBe(['waited' => true, 'value' => false, 'error' => null])
        ->and($this->pair->on(fn (): string => Pay::basket($basketId)[0]))->toBe('paid')->and(($this->end)()[1])->toBe('confirmed');
})->with(RacePair::LEVELS);

it('M4: the money comes while the patient lets the time go: a consult, or a debt with the money in the books', function (string $level, bool $moneyFirst): void {
    $id = ($this->start)($this->booking);
    ($this->press)($id);
    $version = $this->pair->on(fn (): string => MyBookingFixtures::version($this->booking->id));
    $cancel = fn (): string => MyBookingFixtures::cancel($this->user, $this->booking->id, null, version: $version)->status;

    $answer = $moneyFirst ? $this->pair->raceThenAgain($level, ($this->settle)($id), $cancel) : $this->pair->raceThenAgain($level, $cancel, ($this->settle)($id));

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBe($moneyFirst ? 'share_changed' : null)
        ->and(($this->end)())->toBe($moneyFirst ? [['paid'], 'confirmed', [1100 => 500, 2100 => 400, 4110 => 100]] : [['paid cancelled_before'], 'cancelled', [1100 => 500, 2210 => 500]]);
})->with(RacePair::LEVELS)->with(['the money first' => true, 'the cancel first' => false]);

it('M5: the money comes while a due arises: it is recorded and buys (G2)', function (string $level, bool $moneyFirst): void {
    $before = $this->pair->committed(fn (): Booking => Pay::booked($this->user, $this->personId, BookingFixtures::slot($this->doctor, '2027-01-18 09:00')));
    $id = ($this->start)($this->booking);
    ($this->press)($id);
    $arises = fn (): string => Pay::due($before, 100)->status;

    $answer = $moneyFirst ? $this->pair->raceThenAgain($level, ($this->settle)($id), $arises) : $this->pair->raceThenAgain($level, $arises, ($this->settle)($id));

    expect($answer['error'])->toBeNull()->and(($this->end)()[0])->toBe(['paid'])->and(($this->end)()[1])->toBe('confirmed')->and(($this->end)()[2][1200])->toBe(100);
})->with(RacePair::LEVELS)->with(['the money first' => true, 'the due first' => false]);

it('M6: two baskets want the same 100 taka of one wallet: one has them', function (string $level): void {
    $other = $this->pair->committed(function (): Booking {
        Pay::wallet($this->user->id, 100);
        $child = BookingFixtures::child(Person::query()->findOrFail($this->personId));

        return Pay::booked($this->user, $child->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
    });
    $tap = fn (Booking $booking): Closure => fn (): ?string => Pay::start($this->user, $booking->id, true, 400)->paymentId;

    $answer = $this->pair->raceThenAgain($level, $tap($this->booking), $tap($other));

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBe('price_changed')->and(($this->end)()[0])->toBe(['pending'])->and(($this->end)()[2])->toBe([1000 => 100, 2220 => 100]);
})->with(RacePair::LEVELS);

it('M6, the wallet is emptied by something that does not hold the login: the new sum is shown, not an error', function (string $level): void {
    $this->pair->committed(fn () => Pay::wallet($this->user->id, 100));
    $empties = fn (): string => app(Postings::class)->walletHeld((string) Str::uuid7(), $this->user->id, 100);

    $answer = $this->pair->raceThenAgain($level, $empties, fn (): ?string => Pay::start($this->user, $this->booking->id, true, 400)->paymentId);

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'price_changed'])
        ->and(($this->end)())->toBe([[], 'pending_payment', [1000 => 100, 2220 => 100]]);
})->with(RacePair::LEVELS);

it('paying waits for whoever holds the person, the time or the booking: each of the three is taken before the money', function (string $level, string $row): void {
    $holds = fn (): mixed => match ($row) {
        'person' => app(PersonGuard::class)->hold($this->personId),
        'time' => app(SlotDesk::class)->lock($this->slot),
        'booking' => DB::update('UPDATE bookings SET updated_at = updated_at WHERE id = ?', [$this->booking->id]),
    };
    $takes = function (): string {
        app(BookingPurpose::class)->lock($this->booking->id);

        return 'taken';
    };

    expect($this->pair->raceThenAgain($level, $holds, $takes))->toBe(['waited' => true, 'value' => 'taken', 'error' => null]);
})->with(RacePair::LEVELS)->with(['person', 'time', 'booking']);

it('M7: two workers settle one debt: one refund', function (string $level): void {
    $id = ($this->start)($this->booking);
    ($this->press)($id);
    $this->pair->on(($this->settle)($id));
    $this->pair->on(fn () => MyBookingFixtures::cancel($this->user, $this->booking->id, 10000, 'original_method'));
    $work = function (): bool {
        app()->forgetScopedInstances();

        return app(SettleBookingDebts::class)->handle($this->booking->id);
    };

    $answer = $this->pair->raceThenAgain($level, $work, $work);

    expect($answer)->toBe(['waited' => true, 'value' => false, 'error' => null])->and($this->pair->on(fn (): array => Pay::refunds()))->toBe([['patient_cancel', 'approved', 500, 0, 500]])
        ->and(($this->end)()[2])->toBe([1100 => 500, 2210 => 500]);
})->with(RacePair::LEVELS);

it('M17: a new tap crosses the answer to the old attempt: one buys, the other is closed or goes back', function (string $level, bool $moneyFirst): void {
    $this->pair->committed(fn () => Pay::wallet($this->user->id, 100));
    $id = ($this->start)($this->booking);
    ($this->press)($id);
    $tap = fn (): ?string => Pay::start($this->user, $this->booking->id, true, 400)->paymentId;

    $answer = $moneyFirst ? $this->pair->raceThenAgain($level, ($this->settle)($id), $tap) : $this->pair->raceThenAgain($level, $tap, ($this->settle)($id));

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBe($moneyFirst ? 'nothing_to_pay' : null)
        ->and(($this->end)())->toBe($moneyFirst ? [['paid'], 'confirmed', [1000 => 100, 1100 => 500, 2100 => 400, 2200 => 100, 4110 => 100]]
            : [['paid basket_changed', 'pending'], 'pending_payment', [1000 => 100, 1100 => 500, 2210 => 500, 2220 => 100]]);
})->with(RacePair::LEVELS)->with(['the money first' => true, 'the tap first' => false]);

it('N11: two bookings of one person are paid at one moment while a due is open: one takes it along, the other waits', function (string $level): void {
    $other = $this->pair->committed(function (): Booking {
        $other = Pay::booked($this->user, $this->personId, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
        Pay::due($other, 100);

        return $other;
    });
    $tap = fn (Booking $booking): Closure => fn (): ?string => Pay::start($this->user, $booking->id, shown: 600)->paymentId;

    $answer = $this->pair->raceThenAgain($level, $tap($this->booking), $tap($other));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'due_in_other_payment'])->and(($this->end)()[0])->toBe(['pending']);
})->with(RacePair::LEVELS);

it('N13: two logins of one family tap at one moment: one attempt starts', function (string $level): void {
    $caregiver = $this->pair->committed(fn (): User => BookingFixtures::caregiver(Person::query()->findOrFail($this->personId), ['bookings', 'payments']));
    $tap = fn (User $user): Closure => fn (): ?string => Pay::start($user, $this->booking->id)->paymentId;

    $answer = $this->pair->raceThenAgain($level, $tap($this->user), $tap($caregiver));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'being_paid_by_another'])->and(($this->end)()[0])->toBe(['pending']);
})->with(RacePair::LEVELS);

it('two second persons answer at one moment about a sum that has changed: it is asked again once, and nothing is paid or ended', function (string $level, bool $secondAgrees): void {
    app()->bind(PermissionLookup::class, fn (): PermissionLookup => new class implements PermissionLookup
    {
        public function permissionsFor(User $user): array
        {
            return [AccountPermissions::ACTING_FOR, ...MoneyRights::OFFICE_CANCEL];
        }
    });
    [$ann, $ben, $cem] = $this->pair->committed(fn (): array => [OfficeFixtures::office(), OfficeFixtures::office(), OfficeFixtures::office()]);
    $this->pair->on(fn () => DB::table('bookings')->where('id', $this->booking->id)->update(['fee_taka' => 2500]));
    $pay = function (Booking $booking, int $shown): void {
        $id = ($this->start)($booking, false, $shown);
        ($this->press)($id);
        $this->pair->on(($this->settle)($id));
    };
    $pay($this->booking, 2500);
    $this->pair->committed(fn () => Pay::pass($this->booking->refresh(), feeTaka: 3500));
    $this->clock->set('2027-01-16 17:00:00');
    $asked = $this->pair->on(function () use ($ann): string {
        app()->forgetScopedInstances();
        app(CancelBooking::class)->handle($this->booking->id, CancelBy::office($ann, true, null, 'The patient called.', MyBookingFixtures::version($this->booking->id)));
        app()->forgetScopedInstances();
        app(SettleBookingDebts::class)->handle($this->booking->id);

        return Refund::query()->sole()->id;
    });
    // The due goes along with the other booking, so 3,500 would leave on a yes to 2,500.
    $pay($this->pair->committed(fn (): Booking => Pay::booked($this->user, $this->personId, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'))), 1500);
    $books = ($this->end)()[2];
    // The refusal is caught here: it must not take back what the transaction around it wrote.
    $answers = fn (User $by, bool $agrees): Closure => function () use ($by, $agrees, $asked): string {
        app()->forgetScopedInstances();
        try {
            app(SettleBookingDebts::class)->decide($this->booking->id, $by, $agrees, $asked);
        } catch (PaymentProblem $e) {
            return $e->problem.' '.$e->facts['taka'];
        }

        return 'taken';
    };

    $answer = $this->pair->raceThenAgain($level, $answers($ben, true), $answers($cem, $secondAgrees));

    expect($answer)->toBe(['waited' => true, 'value' => 'refund_changed 3500', 'error' => null])
        ->and(array_count_values(array_column($this->pair->on(fn (): array => Pay::refunds()), 1)))->toBe(['rejected' => 1, 'requested' => 2])->and(($this->end)()[2])->toBe($books);
})->with(RacePair::LEVELS)->with(['the second says yes' => true, 'the second says no' => false]);

it('M20: the office gives above the rule for two bookings of one payer at one moment: the second one waits for a second person', function (string $level): void {
    [$ann, $other] = $this->pair->committed(fn (): array => [OfficeFixtures::office(), Pay::booked($this->user, $this->personId, BookingFixtures::slot($this->doctor, '2027-01-17 09:30'))]);
    $this->pair->on(fn () => DB::table('bookings')->whereIn('id', [$this->booking->id, $other->id])->update(['fee_taka' => 1900]));
    foreach ([$this->booking, $other] as $booking) {
        $id = ($this->start)($booking, false, 1900);
        ($this->press)($id);
        $this->pair->on(($this->settle)($id));
    }
    // Ten hours before: the rule gives half, the office gives all.
    $this->clock->set('2027-01-16 17:00:00');
    foreach ([$this->booking, $other] as $booking) {
        $this->pair->on(function () use ($booking, $ann): void {
            app()->forgetScopedInstances();
            app(CancelBooking::class)->handle($booking->id, CancelBy::office($ann, true, null, 'The patient called.', MyBookingFixtures::version($booking->id)));
        });
    }
    $settle = static fn (Booking $booking): Closure => static function () use ($booking): bool {
        app()->forgetScopedInstances();

        return app(SettleBookingDebts::class)->handle($booking->id);
    };

    $answer = $this->pair->raceThenAgain($level, $settle($this->booking), $settle($other));

    expect($answer)->toBe(['waited' => true, 'value' => false, 'error' => null])
        ->and(array_column($this->pair->on(fn (): array => Pay::refunds()), 1))->toBe(['approved', 'requested']);
})->with(RacePair::LEVELS);
