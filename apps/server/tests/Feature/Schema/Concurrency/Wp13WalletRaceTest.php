<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Support\AccountPermissions;
use App\Modules\Booking\Models\Booking;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Payments\Actions\Approvals\DecideApproval;
use App\Modules\Payments\Actions\Checkout\StartPayment;
use App\Modules\Payments\Actions\Dues\WaiveDue;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Actions\Wallet\AdjustWallet;
use App\Modules\Payments\Actions\Wallet\AskBankAboutWalletPayout;
use App\Modules\Payments\Actions\Wallet\AskWalletPayout;
use App\Modules\Payments\Actions\Wallet\DecideWalletPayout;
use App\Modules\Payments\Actions\Wallet\SendWalletPayout;
use App\Modules\Payments\Actions\Wallet\StopWalletPayout;
use App\Modules\Payments\Gateway\PracticeRefund;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\WalletPayout;
use App\Modules\Payments\Support\MoneyRights;
use App\Modules\Payments\Support\PayoutAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RacePair;
use Tests\Support\RefundFixtures as Back;

/*
 * The races of the wallet and of dues (plan-WP-13 "Lock order", M10, M16 and M19): two connections that commit, at READ COMMITTED and at
 * REPEATABLE READ. The same taka never leaves a wallet twice, and one payout is sent once.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    // As in Wp13RefundRaceTest: this database holds no roles.
    $all = [...PermissionKeys::all(), ...array_values(MoneyRights::OF_KIND), MoneyRights::HAND_REFUND, AccountPermissions::ACTING_FOR];
    app()->bind(PermissionLookup::class, fn (): PermissionLookup => new class($all) implements PermissionLookup
    {
        /** @param list<string> $all */
        public function __construct(private readonly array $all) {}

        public function permissionsFor(User $user): array
        {
            return $this->all;
        }
    });
    $this->pair = new RacePair;
    [$this->ann, $this->ben, $this->user, $this->personId, $this->doctor] = $this->pair->committed(function (): array {
        BookingFixtures::shop();
        Pay::books();
        [$user, $person] = BookingFixtures::patient();

        return [OfficeFixtures::office(['FIN'], 'Ann Office'), OfficeFixtures::office(['FIN'], 'Ben Office'), $user, $person->id, CalendarFixtures::doctor()];
    });
    $this->booking = fn (int $day): Booking => $this->pair->committed(fn (): Booking => Pay::booked($this->user, $this->personId, BookingFixtures::slot($this->doctor, "2027-01-{$day} 09:00")));
    $this->pays = function (Booking $booking): void {
        $id = (string) $this->pair->on(fn (): ?string => Pay::start($this->user, $booking->id)->paymentId);
        $this->pair->on(fn () => Pay::press($id));
        $this->pair->on(fn () => Pay::check($id));
    };
    /** 500 taka by card, all of it in the wallet by now. */
    $this->fromCard = function (): void {
        $booking = ($this->booking)(17);
        ($this->pays)($booking);
        $this->pair->on(fn () => MyBookingFixtures::cancel($this->user, $booking->id, 10000, 'wallet'));
        $this->pair->on(fn () => app(SettleBookingDebts::class)->handle($booking->id));
    };
    $this->gift = fn (int $taka) => $this->pair->committed(fn () => Pay::wallet($this->user->id, $taka));
    $this->asks = fn (int $taka): Closure => function () use ($taka): int {
        app()->forgetScopedInstances();

        return count(app(AskWalletPayout::class)->handle($this->user, $taka, new PayoutAccount('Rahima Khatun', 'Sample Bank', 'Mirpur', '1234567890123')));
    };
    $this->agrees = fn (string $id): Closure => function () use ($id): void {
        app()->forgetScopedInstances();
        app(DecideApproval::class)->handle($this->ben, $id, true);
    };
    $this->end = fn (): array => $this->pair->on(static fn (): array => [WalletPayout::query()->orderBy('id')->pluck('status')->all(), Pay::balances()]);
});

afterEach(function (): void {
    $this->pair->on(fn () => DB::table('ledger_balances')->delete());
    $this->pair->down();
});

it('M16: the wallet is emptied while a booking is paid from it: one of the two', function (string $level, bool $outFirst): void {
    ($this->fromCard)();
    $next = ($this->booking)(18);
    $out = ($this->asks)(500);
    $pay = fn (): ?string => app(StartPayment::class)->handle($this->user, 'booking', $next->id, true, 0)->paymentId;
    $answer = $outFirst ? $this->pair->raceThenAgain($level, $out, $pay) : $this->pair->raceThenAgain($level, $pay, $out);

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => $outFirst ? 'price_changed' : 'too_much']);
    [$payouts, $balances] = ($this->end)();
    expect($payouts)->toBe($outFirst ? ['approved'] : [])->and($balances)->toBe($outFirst ? [1100 => 500, 2210 => 500] : [1100 => 500, 2100 => 400, 4110 => 100]);
})->with(RacePair::LEVELS)->with(['the money out first' => true, 'the booking first' => false]);

it('is asked for twice at one moment: one round of it', function (string $level): void {
    ($this->fromCard)();
    ($this->gift)(200);
    expect($this->pair->raceThenAgain($level, ($this->asks)(100), ($this->asks)(100)))->toBe(['waited' => true, 'value' => null, 'error' => 'payout_runs'])
        ->and(($this->end)()[0])->toBe(['approved']);
})->with(RacePair::LEVELS);

it('M19: two workers send one payout: one call with one number', function (string $level): void {
    ($this->fromCard)();
    $this->pair->on(($this->asks)(500));
    $id = $this->pair->on(static fn (): string => WalletPayout::query()->sole()->id);
    $send = static function () use ($id): int {
        app()->forgetScopedInstances();
        app(SendWalletPayout::class)->handle($id);

        return Back::taken();
    };
    expect($this->pair->raceThenAgain($level, $send, $send))->toBe(['waited' => true, 'value' => 1, 'error' => null])
        ->and(($this->end)())->toBe([['initiated'], [1100 => 500, 2210 => 500]]);
})->with(RacePair::LEVELS);

it('two workers read the last word of the bank: one entry', function (string $level, PracticeRefund $word): void {
    ($this->fromCard)();
    $this->pair->on(($this->asks)(500));
    $id = $this->pair->on(static fn (): string => WalletPayout::query()->sole()->id);
    $this->pair->on(static fn () => Back::play($word));
    $this->pair->on(static fn () => app(SendWalletPayout::class)->handle($id));
    $this->clock->advance('6 hours');
    $ask = static function () use ($id): void {
        app()->forgetScopedInstances();
        app(AskBankAboutWalletPayout::class)->handle($id);
    };
    expect($this->pair->raceThenAgain($level, $ask, $ask))->toBe(['waited' => true, 'value' => null, 'error' => null])
        ->and(($this->end)())->toBe($word === PracticeRefund::Refunded ? [['paid'], []] : [['failed'], [1100 => 500, 2200 => 500]]);
})->with(RacePair::LEVELS)->with(['done' => PracticeRefund::Refunded, 'it never heard of it' => PracticeRefund::Lost]);

it('the owner stops it while the second person agrees: the money stays in the wallet', function (string $level, bool $stopFirst): void {
    ($this->gift)(200);
    $this->pair->on(($this->asks)(200));
    $id = $this->pair->on(static fn (): string => WalletPayout::query()->sole()->id);
    $asked = $this->pair->on(fn (): string => app(DecideWalletPayout::class)->ask($this->ann, $id, 'pay', 'The name on the account is right.')->id);
    $stop = function () use ($id): void {
        app()->forgetScopedInstances();
        app(StopWalletPayout::class)->handle($this->user, $id);
    };
    $answer = $stopFirst ? $this->pair->raceThenAgain($level, $stop, ($this->agrees)($asked)) : $this->pair->raceThenAgain($level, ($this->agrees)($asked), $stop);
    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => $stopFirst ? 'nothing_waits' : null])
        ->and(($this->end)())->toBe([[$stopFirst ? 'refused' : 'failed'], [1000 => 200, 2200 => 200]]);
})->with(RacePair::LEVELS)->with(['stopped first' => true, 'agreed first' => false]);

it('the owner stops it while it is written down as paid: one of the two', function (string $level): void {
    ($this->gift)(200);
    $this->pair->on(($this->asks)(200));
    $id = $this->pair->on(static fn (): string => WalletPayout::query()->sole()->id);
    $asked = $this->pair->on(fn (): string => app(DecideWalletPayout::class)->ask($this->ann, $id, 'pay', 'The name on the account is right.')->id);
    $this->pair->on(($this->agrees)($asked));
    $this->clock->advance('48 hours');
    $paid = fn () => app(DecideWalletPayout::class)->paid($this->ann, $id, 'BEFTN 4711');
    $stop = fn () => app(StopWalletPayout::class)->handle($this->user, $id);
    expect($this->pair->raceThenAgain($level, $paid, $stop))->toBe(['waited' => true, 'value' => null, 'error' => 'nothing_waits'])->and(($this->end)())->toBe([['paid'], []]);
})->with(RacePair::LEVELS);

it('goodwill twice for one payer at one moment: the second one waits for a second person', function (string $level): void {
    $gives = fn (User $by): Closure => function () use ($by): bool {
        app()->forgetScopedInstances();

        return app(AdjustWallet::class)->handle($by, $this->user->id, 'up', 1200, 'The call broke down twice.');
    };
    expect($this->pair->raceThenAgain($level, $gives($this->ann), $gives($this->ben)))->toBe(['waited' => true, 'value' => false, 'error' => null])
        ->and(($this->end)()[1])->toBe([2200 => 1200, 5150 => 1200])->and($this->pair->on(static fn (): int => MoneyApproval::query()->where('status', 'pending')->count()))->toBe(1);
})->with(RacePair::LEVELS);

it('M10: a due is let go while somebody pays it: one of the two', function (string $level, bool $waiveFirst): void {
    $booking = ($this->booking)(17);
    ($this->pays)($booking);
    $due = $this->pair->committed(fn (): PatientDue => Pay::pass($booking->refresh(), 700));
    $waive = function () use ($due): bool {
        app()->forgetScopedInstances();

        return app(WaiveDue::class)->handle($this->ann, $due->id, 'The call broke down twice.');
    };
    $pay = fn (): bool => app(StartPayment::class)->handle($this->user, 'fee_difference', $due->id, false, 200)->paymentId !== null;
    $answer = $waiveFirst ? $this->pair->raceThenAgain($level, $waive, $pay) : $this->pair->raceThenAgain($level, $pay, $waive);
    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => $waiveFirst ? 'nothing_to_pay' : 'due_in_basket'])
        ->and($this->pair->on(static fn (): string => $due->refresh()->status))->toBe($waiveFirst ? 'waived' : 'open');
})->with(RacePair::LEVELS)->with(['let go first' => true, 'paid first' => false]);
