<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Ledger\Book;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\JournalLine;
use App\Core\Ledger\LedgerAccounts;
use App\Core\Ledger\LedgerPoster;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Payments\Actions\Payouts\ApproveBatch;
use App\Modules\Payments\Actions\Payouts\MakeBatch;
use App\Modules\Payments\Actions\Withdrawals\AskWithdrawal;
use App\Modules\Payments\Actions\Withdrawals\DecideWithdrawal;
use App\Modules\Payments\Contracts\PayoutAccount;
use App\Modules\Payments\Jobs\ReleaseEarningsJob;
use App\Modules\Payments\Models\PayoutItem;
use App\Modules\Payments\Models\PayoutRun;
use App\Modules\Payments\Models\WithdrawalRequest;
use App\Modules\Payments\Support\DoctorBalance;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** The money of a doctor on its way from a consult to the bank, for the tests of WP-13c. Every step goes through the Actions. */
final class DoctorMoneyFixtures
{
    public const string NUMBER = '1234567890123';

    /** The consult is over, and the office has said how the service was (what WP-16 will do). */
    public static function over(Booking $booking, string $endedAt, ?string $outcome = 'enough'): void
    {
        $written = DB::table('consults')->where('booking_id', $booking->id)->update(['ended_at' => $endedAt, 'service_outcome' => $outcome]);
        $written === 1 || throw new LogicException('this booking has no consult');
    }

    public static function release(): void
    {
        app()->forgetScopedInstances();
        app()->call([new ReleaseEarningsJob, 'handle']);
    }

    /** @return array{0: int, 1: int, 2: int} waiting, ready, in a payout */
    public static function books(string $doctorId): array
    {
        $balance = app(DoctorBalance::class);

        return [$balance->waiting($doctorId), $balance->ready($doctorId), $balance->inPayout($doctorId)];
    }

    /** Ready money, from nowhere in particular. Below zero: a refund took more than there was. */
    public static function ready(string $doctorId, int $taka): void
    {
        $accounts = app(LedgerAccounts::class);
        [$bank, $doctor] = [$accounts->shared('1000-bank'), $accounts->forOwner(DoctorBalance::READY, 'doctor', $doctorId)];
        app(LedgerPoster::class)->post(Book::MoneyBdt, EntryKind::GatewaySettlement, 'opening', (string) Str::uuid7(), $taka > 0
            ? [JournalLine::debit($bank, $taka), JournalLine::credit($doctor, $taka)] : [JournalLine::debit($doctor, -$taka), JournalLine::credit($bank, -$taka)]);
    }

    /** With a phone number, as everybody who signed up. */
    public static function login(string $doctorId): User
    {
        $login = User::query()->findOrFail(Doctor::query()->findOrFail($doctorId)->user_id);
        $login->phone_hash === null && $login->forceFill(User::factory()->withPhone()->make()->only(['phone_enc', 'phone_hash']))->save();

        return $login;
    }

    /** The login of this doctor as a real one: with the role, a phone and a second step, able to open the console. */
    public static function working(string $doctorId): User
    {
        $login = self::login($doctorId);
        UserRole::factory()->code('DOC')->create(['user_id' => $login->id]);
        UserTwoFactor::factory()->create(['user_id' => $login->id, 'method' => 'pin', 'enabled' => true]);

        return $login->refresh();
    }

    /** An account that has stood long enough. */
    public static function account(string $doctorId, string $number = self::NUMBER, int $daysAgo = 30): void
    {
        $account = new PayoutAccount(PayoutAccount::BANK, 'Dr Test', 'City Bank', 'Dhanmondi', $number);
        Doctor::query()->findOrFail($doctorId)->forceFill(['payout_account_enc' => $account->toText(), 'payout_account_changed_at' => app(Clock::class)->now()->subDays($daysAgo)])->save();
    }

    /** A doctor with an account and this much ready money. */
    public static function doctor(int $taka): string
    {
        $doctorId = CalendarFixtures::doctor();
        self::account($doctorId);
        self::ready($doctorId, $taka);

        return $doctorId;
    }

    public static function ask(string $doctorId, int $taka): WithdrawalRequest
    {
        app()->forgetScopedInstances();

        return app(AskWithdrawal::class)->handle(self::login($doctorId), $taka);
    }

    public static function approved(User $by, string $doctorId, int $taka): WithdrawalRequest
    {
        $request = self::ask($doctorId, $taka);
        app(DecideWithdrawal::class)->approve($by, $request->id) || throw new LogicException('it was not covered');

        return $request->refresh();
    }

    public static function batch(User $by, WithdrawalRequest ...$requests): PayoutRun
    {
        app()->forgetScopedInstances();
        $run = app(MakeBatch::class)->handle($by, array_map(static fn (WithdrawalRequest $one): string => $one->id, array_values($requests)), '2027-01-18');
        PayFixtures::commitChecks();

        return $run;
    }

    /** The item of this request in a batch that a second person approved. */
    public static function sent(User $maker, User $approver, WithdrawalRequest $request): PayoutItem
    {
        $run = self::batch($maker, $request);
        app()->forgetScopedInstances();
        app(ApproveBatch::class)->handle($approver, $run->id);

        return PayoutItem::query()->where('withdrawal_request_id', $request->id)->sole();
    }

    public static function status(WithdrawalRequest $request): string
    {
        return WithdrawalRequest::query()->findOrFail($request->id)->status;
    }
}
