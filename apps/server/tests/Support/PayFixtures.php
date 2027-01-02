<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Ledger\Book;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\JournalLine;
use App\Core\Ledger\LedgerAccounts;
use App\Core\Ledger\LedgerPoster;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Booking\Actions\Booking\GiveBookingConsent;
use App\Modules\Booking\Jobs\ReleaseUnpaidBookingsJob;
use App\Modules\Booking\Models\Booking;
use App\Modules\DoctorPortal\Models\BookingIntervention;
use App\Modules\Payments\Actions\Checkout\LetGoOfBasket;
use App\Modules\Payments\Actions\Checkout\SettlePayment;
use App\Modules\Payments\Actions\Checkout\StartPayment;
use App\Modules\Payments\Contracts\BankPage;
use App\Modules\Payments\Contracts\BankRefund;
use App\Modules\Payments\Contracts\PaymentGateway;
use App\Modules\Payments\Contracts\PaymentOrder;
use App\Modules\Payments\Contracts\RefundOrder;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Gateway\PracticeGateway;
use App\Modules\Payments\Jobs\IssueMissingPapersJob;
use App\Modules\Payments\Jobs\SettleBookingDebtsJob;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\ConsultShare;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\StartedPayment;
use Closure;
use Database\Factories\Payments\PatientDueFactory;
use Database\Seeders\Core\ChartOfAccountsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use LogicException;

/**
 * Bookings that are paid at the practice bank, for the tests of WP-13a. Every step is one request of its own, and everything goes
 * through the Actions; only wallet money and dues of before are made by hand. Every row goes to the default connection, so a race test
 * can commit it.
 */
final class PayFixtures
{
    /** The website of WP-12 with books: the clock stands at noon of 15 January 2027 in Dhaka. */
    public static function boot(): TestClock
    {
        $clock = FlowsFixtures::boot();
        BookingFixtures::shop();
        self::books();
        // Each test says itself when a debt is settled, and when a paper is written: otherwise each payment of each test would write one, with
        // its audit row, its notice and a call to the PDF maker. PaperChainTest runs the whole way without this.
        Queue::fake([SettleBookingDebtsJob::class, IssueMissingPapersJob::class]);

        return $clock;
    }

    public static function books(): void
    {
        (new ChartOfAccountsSeeder)->run();
    }

    /** A booking that holds this time, with the yes to the consult, so it may be paid. */
    public static function booked(User $user, string $personId, string $slotId): Booking
    {
        app()->forgetScopedInstances();
        $booking = BookingFixtures::held($user, $personId, $slotId);
        app(GiveBookingConsent::class)->handle($user, $personId, $booking->id, 1, 'en');

        return $booking->refresh();
    }

    /** A tap on "pay". $shown null: the page showed the right sum. */
    public static function start(User $user, string $bookingId, bool $useWallet = false, int $shown = BookingFixtures::FEE, bool $instead = false): StartedPayment
    {
        app()->forgetScopedInstances();

        $started = app(StartPayment::class)->handle($user, 'booking', $bookingId, $useWallet, $shown, $instead);
        self::commitChecks();

        return $started;
    }

    /** The patient presses a button on the bank page. */
    public static function press(string $paymentId, PracticeButton $button = PracticeButton::Paid): void
    {
        $payment = Payment::query()->findOrFail($paymentId);
        $keptUntil = Checkout::query()->findOrFail($payment->checkout_id)->expires_at;
        app(PracticeGateway::class)->press($payment->tran_id, $button, $keptUntil);
    }

    /** What CheckPaymentJob does: ask the bank, settle with its answer. */
    public static function check(string $paymentId): Payment
    {
        app()->forgetScopedInstances();
        $payment = Payment::query()->findOrFail($paymentId);
        app(SettlePayment::class)->handle($paymentId, app(PracticeGateway::class)->ask($payment->tran_id));

        return $payment->refresh();
    }

    /** The kept time is over: the job of WP-12 frees it, and the basket lets go. */
    public static function runOut(TestClock $clock, Booking $booking): void
    {
        $clock->set($booking->pay_by->addSecond());
        app()->forgetScopedInstances();
        app()->call([new ReleaseUnpaidBookingsJob, 'handle']);
        foreach (Checkout::query()->where('purpose_id', $booking->id)->pluck('id') as $id) {
            app(LetGoOfBasket::class)->handle($id);
        }
    }

    /** @return list<array{0: string, 1: string, 2: int, 3: int, 4: int}> every refund: reason, status, amount, into the wallet, still to send */
    public static function refunds(): array
    {
        return array_values(Refund::query()->orderBy('id')->get()->map(static fn (Refund $one): array => [$one->reason_code, $one->status, $one->amount_taka, $one->wallet_taka, $one->to_send_taka])->all());
    }

    /** The refund of this booking that waits for a second person, as their page shows it; some other id when none waits. */
    public static function waitingRow(string $bookingId): string
    {
        return Refund::query()->where('booking_id', $bookingId)->where('status', 'requested')->orderBy('id')->value('id') ?? (string) Str::uuid7();
    }

    /** Started, paid at the bank and settled. */
    public static function paid(User $user, string $bookingId, bool $useWallet = false, int $shown = BookingFixtures::FEE): Payment
    {
        $started = self::start($user, $bookingId, $useWallet, $shown);
        self::press((string) $started->paymentId);

        return self::check((string) $started->paymentId);
    }

    /** Money in the wallet, from nowhere in particular. */
    public static function wallet(string $userId, int $taka): void
    {
        $accounts = app(LedgerAccounts::class);
        app(LedgerPoster::class)->post(Book::MoneyBdt, EntryKind::GatewaySettlement, 'opening', (string) Str::uuid7(), [
            JournalLine::debit($accounts->shared('1000-bank'), $taka), JournalLine::credit($accounts->forOwner('2200-patient-wallet', 'user', $userId), $taka),
        ]);
    }

    /** An open due of this booking, with money behind it in the books. The login that booked owes it. */
    public static function due(Booking $booking, int $taka): PatientDue
    {
        $accounts = app(LedgerAccounts::class);
        $due = PatientDue::factory()->create(['person_id' => $booking->person_id, 'payer_user_id' => $booking->booked_by_user_id, 'booking_id' => $booking->id, 'amount_taka' => $taka,
            'raised_entry_id' => PatientDueFactory::sampleEntryId(EntryKind::FeeDifference)]);
        app(LedgerPoster::class)->post(Book::MoneyBdt, EntryKind::FeeDifference, 'sample', $due->id, [
            JournalLine::debit($accounts->forOwner('1200-patient-dues-receivable', 'user', $due->payer_user_id), $taka), JournalLine::credit($accounts->shared('4110-consult-revenue'), $taka),
        ]);

        return $due->refresh();
    }

    /**
     * The consult goes to a dearer doctor before it begins, the difference is kept as a due: what PassMoney will do (P9, WP-13b). Our part
     * stays the one the booking was sold with.
     */
    public static function pass(Booking $booking, int $feeTaka): PatientDue
    {
        return DB::transaction(function () use ($booking, $feeTaka): PatientDue {
            $earning = DoctorEarning::query()->where('booking_id', $booking->id)->whereNull('ended_at')->sole();
            $newDoctor = CalendarFixtures::doctor();
            $share = $feeTaka - intdiv(2 * $feeTaka * $booking->platform_fee_bp + 10000, 20000);
            $more = $feeTaka - $booking->fee_taka;
            $interventionId = (string) BookingIntervention::factory()->create(['booking_id' => $booking->id])->getKey();
            $entryId = app(Postings::class)->doctorChanged($interventionId, new ConsultShare($earning->doctor_id, $earning->share_taka), new ConsultShare($newDoctor, $share),
                $booking->fee_taka - $earning->share_taka, [$booking->booked_by_user_id => $more]);
            $earning->forceFill(['clawed_back_taka' => $earning->share_taka, 'ended_at' => app(Clock::class)->now()])->save();
            DoctorEarning::query()->create(['doctor_id' => $newDoctor, 'kind' => 'consult', 'booking_id' => $booking->id, 'share_taka' => $share,
                'earned_at' => app(Clock::class)->now(), 'posted_entry_id' => $entryId]);
            DB::table('bookings')->where('id', $booking->id)->update(['fee_taka' => $feeTaka]);

            return PatientDue::factory()->create(['person_id' => $booking->person_id, 'payer_user_id' => $booking->booked_by_user_id, 'booking_id' => $booking->id,
                'booking_intervention_id' => $interventionId, 'amount_taka' => $more, 'raised_entry_id' => $entryId])->refresh();
        });
    }

    /** As on a real website. The setting itself refuses while sample doctors can be booked. */
    public static function sampleModeOff(): void
    {
        SmallAccount::aside(fn () => DB::table('setting_definitions')->where('key', 'system.sample_mode')->update(['default_value' => 'false']));
        DB::table('setting_changes')->where('key', 'system.sample_mode')->exists() && throw new LogicException('the setting was changed by hand');
        app(SettingsService::class)->forget(['system.sample_mode']);
    }

    /** Two logins of one human: the same phone number. */
    public static function samePhone(User $one, User $other): void
    {
        DB::update('UPDATE users SET (phone_hash, phone_enc) = (SELECT phone_hash, phone_enc FROM users WHERE id = ?) WHERE id = ?', [$other->id, $one->id]);
    }

    public static function set(string $key, mixed $value): void
    {
        app(SettingsService::class)->asSystem()->set($key, $value, SettingScope::global(), 'Test');
    }

    /**
     * Every account that has a balance, all owners of one code together, each positive on its own side.
     *
     * @return array<int, int> the four digits of the account => taka
     */
    public static function balances(): array
    {
        $taka = [];
        foreach (DB::table('ledger_balances')->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_balances.account_id')
            ->where('ledger_accounts.book', 'money_bdt')->orderBy('code')->get(['code', 'balance']) as $row) {
            $account = (int) substr($row->code, 0, 4);
            $taka[$account] = ($taka[$account] ?? 0) + (int) $row->balance;
        }

        return array_filter($taka);
    }

    /** @return array{0: string, 1: int, 2: int, 3: int, 4: int} status, price, dues, wallet, to pay by card */
    public static function basket(?string $id = null): array
    {
        $basket = $id === null ? Checkout::query()->sole() : Checkout::query()->findOrFail($id);

        return [$basket->status, $basket->subtotal_taka, $basket->dues_added_taka, $basket->wallet_used_taka, $basket->total_taka];
    }

    public static function problem(Closure $do): PaymentProblem
    {
        try {
            $do();
        } catch (PaymentProblem $e) {
            return $e;
        }
        throw new LogicException('nothing was refused');
    }

    /**
     * @param  Closure(PaymentOrder|null): BankPage  $open  what the bank of this test does when a page is asked for
     * @param  bool  $ask  it does the same when it is asked about a payment
     */
    public static function bank(Closure $open, bool $ask = false): void
    {
        app()->bind(PracticeGateway::class, fn (): PaymentGateway => new class($open, $ask) implements PaymentGateway
        {
            public function __construct(private readonly Closure $open, private readonly bool $ask) {}

            public function name(): string
            {
                return GatewayBinding::PRACTICE;
            }

            public function minimumTaka(): int
            {
                return GatewayBinding::MINIMUM_TAKA;
            }

            public function clearingAccount(): string
            {
                return GatewayBinding::CLEARING;
            }

            public function open(PaymentOrder $order): BankPage
            {
                return ($this->open)($order);
            }

            public function ask(string $tranId, ?string $valId = null): array
            {
                if ($this->ask) {
                    ($this->open)(null);
                }

                return [];
            }

            public function refund(RefundOrder $order): BankRefund
            {
                return new BankRefund('refused');
            }

            public function refundState(RefundOrder $order): BankRefund
            {
                return new BankRefund('refused');
            }
        });
    }

    /** What the database asks at COMMIT, asked now: a test never commits. */
    public static function commitChecks(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    }
}
