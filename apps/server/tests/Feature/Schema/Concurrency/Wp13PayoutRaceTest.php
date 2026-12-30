<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Ledger\SharedBalances;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Doctors\Actions\ChangePayoutAccount;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\LeftDoctorData;
use App\Modules\Payments\Actions\Approvals\DecideApproval;
use App\Modules\Payments\Actions\Bank\ImportBankFile;
use App\Modules\Payments\Actions\Earnings\ReleaseEarning;
use App\Modules\Payments\Actions\Payouts\ApproveBatch;
use App\Modules\Payments\Actions\Payouts\LeftAccount;
use App\Modules\Payments\Actions\Payouts\MakeBatch;
use App\Modules\Payments\Actions\Payouts\PayItem;
use App\Modules\Payments\Actions\Payouts\StopPayouts;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Actions\Withdrawals\AskWithdrawal;
use App\Modules\Payments\Actions\Withdrawals\CancelWithdrawal;
use App\Modules\Payments\Actions\Withdrawals\DecideWithdrawal;
use App\Modules\Payments\Contracts\PayoutAccount;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PayoutItem;
use App\Modules\Payments\Models\PayoutRun;
use App\Modules\Payments\Models\SettlementImport;
use App\Modules\Payments\Models\SettlementRow;
use App\Modules\Payments\Support\BankColumns;
use App\Modules\Payments\Support\BankFileOrder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorMoneyFixtures as Earn;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RacePair;
use Tests\Support\SheetFixtures as Sheets;

/*
 * The races of the doctor's money (plan-WP-13, "Lock order", M11 to M14): two connections that commit, at READ COMMITTED and at REPEATABLE READ.
 * Whoever wins, a taka stands in one place only and goes out once.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->pair = new RacePair;
    [$this->finance, $this->second] = $this->pair->committed(function (): array {
        BookingFixtures::shop();
        Pay::books();

        return [User::factory()->create(), User::factory()->create()];
    });
    $this->books = fn (string $doctorId): array => $this->pair->on(fn (): array => Earn::books($doctorId));
});

afterEach(function (): void {
    $this->pair->on(fn () => DB::table('ledger_balances')->delete());
    $this->pair->down();
});

it('M11: a refund against the release of the share: taken from what waits or from what is ready, never from both, never from none', function (string $level, bool $releaseFirst): void {
    [$user, $doctor, $booking] = $this->pair->committed(function (): array {
        [$user, $person] = BookingFixtures::patient();
        $doctor = CalendarFixtures::doctor();

        return [$user, $doctor, Pay::booked($user, $person->id, BookingFixtures::slot($doctor, '2027-01-17 09:00'))];
    });
    $this->pair->on(fn () => Pay::paid($user, $booking->id));
    $earningId = $this->pair->committed(function () use ($booking): string {
        Earn::over($booking, '2027-01-17 03:20:00+00');
        $id = DoctorEarning::query()->where('booking_id', $booking->id)->sole()->id;
        DoctorEarning::query()->whereKey($id)->update(['release_at' => '2027-01-24 03:20:00+00']);

        return $id;
    });
    $this->clock->set('2027-01-25 00:00:00');
    $release = static fn (): bool => app(ReleaseEarning::class)->handle($earningId);
    // The call was not enough: half goes back (what WP-16 will write through the door).
    $refund = static function () use ($booking): string {
        DB::table('bookings')->where('id', $booking->id)->update(['refund_bp' => 5000, 'refund_reason' => 'call_not_enough', 'refund_decided_at' => '2027-01-25 00:00:00+00']);
        app(SettleBookingDebts::class)->handle($booking->id);

        return 'refunded';
    };

    $answer = $releaseFirst ? $this->pair->raceThenAgain($level, $release, $refund) : $this->pair->raceThenAgain($level, $refund, $release);

    expect($answer)->toBe(['waited' => true, 'value' => $releaseFirst ? 'refunded' : true, 'error' => null])
        ->and(($this->books)($doctor))->toBe([0, 200, 0]);
})->with(RacePair::LEVELS)->with(['the release first' => true, 'the refund first' => false]);

it('M12: a withdrawal is approved while a refund takes from the same balance: with what is really there, or not at all', function (string $level, bool $approvalFirst): void {
    [$doctor, $request] = $this->pair->committed(function (): array {
        $doctor = Earn::doctor(3000);

        return [$doctor, Earn::ask($doctor, 2800)];
    });
    $approve = fn (): bool => app(DecideWithdrawal::class)->approve($this->finance, $request->id);
    $take = static function () use ($doctor): string {
        DB::transaction(fn () => Earn::ready($doctor, -400));

        return 'taken';
    };

    $answer = $approvalFirst ? $this->pair->raceThenAgain($level, $approve, $take) : $this->pair->raceThenAgain($level, $take, $approve);

    expect($answer)->toBe(['waited' => true, 'value' => $approvalFirst ? 'taken' : false, 'error' => null])
        ->and(($this->books)($doctor))->toBe($approvalFirst ? [0, -200, 2800] : [0, 2600, 0]);
})->with(RacePair::LEVELS)->with(['the approval first' => true, 'the refund first' => false]);

it('two people approve one request at once: booked once', function (string $level): void {
    [$doctor, $request] = $this->pair->committed(function (): array {
        $doctor = Earn::doctor(3000);

        return [$doctor, Earn::ask($doctor, 1000)];
    });
    $approve = fn (User $by): Closure => static fn (): bool => app(DecideWithdrawal::class)->approve($by, $request->id);

    $answer = $this->pair->raceThenAgain($level, $approve($this->finance), $approve($this->second));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'withdrawal_moved'])->and(($this->books)($doctor))->toBe([0, 2000, 1000]);
})->with(RacePair::LEVELS);

it('a doctor takes a request back while it goes into a batch: one of the two', function (string $level, bool $batchFirst): void {
    [$doctor, $request, $login] = $this->pair->committed(function (): array {
        $doctor = Earn::doctor(3000);

        return [$doctor, Earn::approved($this->finance, $doctor, 1000), Earn::login($doctor)];
    });
    $cancel = static function () use ($login, $request): string {
        app(CancelWithdrawal::class)->handle($login, $request->id);

        return 'cancelled';
    };
    $batch = fn (): int => app(MakeBatch::class)->handle($this->finance, [$request->id], '2027-01-18')->total_taka;

    $answer = $batchFirst ? $this->pair->raceThenAgain($level, $batch, $cancel) : $this->pair->raceThenAgain($level, $cancel, $batch);

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'withdrawal_moved'])->and(($this->books)($doctor))->toBe($batchFirst ? [0, 2000, 1000] : [0, 3000, 0]);
})->with(RacePair::LEVELS)->with(['the batch first' => true, 'the doctor first' => false]);

it('a doctor asks twice at once: one request', function (string $level): void {
    $login = $this->pair->committed(fn (): User => Earn::login(Earn::doctor(3000)));
    $ask = static fn (): int => app(AskWithdrawal::class)->handle($login, 2000)->amount_taka;

    expect($this->pair->raceThenAgain($level, $ask, $ask))->toBe(['waited' => true, 'value' => null, 'error' => 'withdrawal_open']);
})->with(RacePair::LEVELS);

it('M13: two batches take one request: one gets it', function (string $level): void {
    $request = $this->pair->committed(fn () => Earn::approved($this->finance, Earn::doctor(3000), 2000));
    $make = fn (User $by): Closure => static fn (): int => app(MakeBatch::class)->handle($by, [$request->id], '2027-01-18')->total_taka;

    $answer = $this->pair->raceThenAgain($level, $make($this->finance), $make($this->second));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'withdrawal_moved'])
        ->and($this->pair->on(fn (): array => [PayoutRun::query()->count(), PayoutItem::query()->count()]))->toBe([1, 1]);
})->with(RacePair::LEVELS);

it('M14: the payouts are stopped while a batch is made or approved: the batch of before, or none', function (string $level, bool $batchFirst, bool $approves): void {
    [$doctor, $request, $run] = $this->pair->committed(function () use ($approves): array {
        $doctor = Earn::doctor(3000);
        $request = Earn::approved($this->finance, $doctor, 2000);

        return [$doctor, $request, $approves ? app(MakeBatch::class)->handle($this->finance, [$request->id], '2027-01-18') : null];
    });
    $batch = function () use ($approves, $request, $run): string {
        $approves ? app(ApproveBatch::class)->handle($this->second, (string) $run?->id) : app(MakeBatch::class)->handle($this->finance, [$request->id], '2027-01-18');

        return 'done';
    };
    $stop = static function () use ($doctor): string {
        app(StopPayouts::class)->afterRecovery($doctor);

        return 'stopped';
    };

    $answer = $batchFirst ? $this->pair->raceThenAgain($level, $batch, $stop) : $this->pair->raceThenAgain($level, $stop, $batch);

    expect($answer)->toBe($batchFirst ? ['waited' => true, 'value' => 'stopped', 'error' => null] : ['waited' => true, 'value' => null, 'error' => 'payout_on_hold']);
})->with(RacePair::LEVELS)->with(['the batch first' => true, 'the hold first' => false])->with(['made' => false, 'approved' => true]);

it('one item is marked paid by two at once: one entry', function (string $level): void {
    $item = $this->pair->committed(function (): PayoutItem {
        $run = app(MakeBatch::class)->handle($this->finance, [Earn::approved($this->finance, Earn::doctor(3000), 2000)->id], '2027-01-18');
        app(ApproveBatch::class)->handle($this->second, $run->id);

        return PayoutItem::query()->sole();
    });
    $pay = fn (User $by): Closure => static function () use ($by, $item): string {
        app(PayItem::class)->handle($by, $item->id, 'BANK-1');

        return 'paid';
    };

    $answer = $this->pair->raceThenAgain($level, $pay($this->finance), $pay($this->second));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'item_moved'])->and(($this->books)($item->doctor_id))->toBe([0, 1000, 0]);
})->with(RacePair::LEVELS);

it('M14: a doctor changes the account while a batch is made: the batch keeps the old account, or is not made at all', function (string $level, bool $batchFirst): void {
    [$login, $request] = $this->pair->committed(function (): array {
        $doctor = Earn::doctor(3000);

        return [Earn::working($doctor), Earn::approved($this->finance, $doctor, 1000)];
    });
    $change = static fn (): bool => app(ChangePayoutAccount::class)->handle($login, new PayoutAccount(PayoutAccount::BANK, 'Somebody Else', 'City Bank', 'Gulshan', '9999999998888'));
    $batch = fn (): int => app(MakeBatch::class)->handle($this->finance, [$request->id], '2027-01-18')->total_taka;

    $answer = $batchFirst ? $this->pair->raceThenAgain($level, $batch, $change) : $this->pair->raceThenAgain($level, $change, $batch);

    expect($answer)->toBe($batchFirst ? ['waited' => true, 'value' => true, 'error' => null] : ['waited' => true, 'value' => null, 'error' => 'payout_account_new'])
        ->and($this->pair->on(fn (): array => PayoutItem::query()->pluck('account_last4')->all()))->toBe($batchFirst ? ['0123'] : []);
})->with(RacePair::LEVELS)->with(['the batch first' => true, 'the doctor first' => false]);

it('M14: a doctor changes the account while a batch is approved: approved with the account of before, or not at all', function (string $level, bool $approvalFirst): void {
    [$login, $run] = $this->pair->committed(function (): array {
        $doctor = Earn::doctor(3000);

        return [Earn::working($doctor), app(MakeBatch::class)->handle($this->finance, [Earn::approved($this->finance, $doctor, 1000)->id], '2027-01-18')];
    });
    $change = static fn (): bool => app(ChangePayoutAccount::class)->handle($login, new PayoutAccount(PayoutAccount::BANK, 'Somebody Else', 'City Bank', 'Gulshan', '9999999998888'));
    $approve = function () use ($run): string {
        app(ApproveBatch::class)->handle($this->second, $run->id);

        return 'approved';
    };

    $answer = $approvalFirst ? $this->pair->raceThenAgain($level, $approve, $change) : $this->pair->raceThenAgain($level, $change, $approve);

    expect($answer)->toBe($approvalFirst ? ['waited' => true, 'value' => true, 'error' => null] : ['waited' => true, 'value' => null, 'error' => 'batch_account_changed'])
        ->and($this->pair->on(fn (): string => $run->refresh()->status))->toBe($approvalFirst ? 'approved' : 'draft');
})->with(RacePair::LEVELS)->with(['the approval first' => true, 'the doctor first' => false]);

it('the working data of a doctor who has left goes while a second person agrees to another account: no number is written back', function (string $level): void {
    // Who may act is not under test here: every key, in the child too.
    app()->instance(PermissionLookup::class, new class implements PermissionLookup
    {
        public function permissionsFor(User $user): array
        {
            return array_column(PermissionCatalogueSeeder::matrix(), 'key');
        }
    });
    [$doctor, $two, $asked] = $this->pair->committed(function (): array {
        [$one, $two, $doctor] = [OfficeFixtures::office(['FIN'], 'Finance One'), OfficeFixtures::office(['FIN'], 'Finance Two'), Earn::doctor(3000)];
        Earn::login($doctor);
        DB::table('doctors')->where('id', $doctor)->update(['status' => 'left', 'is_bookable' => false]);
        $account = new PayoutAccount(PayoutAccount::BANK, 'Dr Test', 'Other Bank', 'Mirpur', '9999988888777');

        return [$doctor, $two, app(LeftAccount::class)->ask($one, $doctor, $account, 'The doctor came in and showed the NID card.')->id];
    });
    // The last money went, then the night removes the data.
    $gone = static function () use ($doctor): string {
        Earn::ready($doctor, -3000);

        return app(LeftDoctorData::class)->handle($doctor)->name;
    };
    $agree = static function () use ($two, $asked): string {
        app(DecideApproval::class)->handle($two, $asked, true);

        return 'agreed';
    };

    $answer = $this->pair->raceThenAgain($level, $gone, $agree);

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'left_account_over'])
        ->and($this->pair->on(fn (): array => [Doctor::query()->findOrFail($doctor)->payout_account_enc, DB::table('money_approvals')->where('id', $asked)->value('account_enc')]))->toBe([null, null]);
})->with(RacePair::LEVELS);

it('the same report of the bank is read twice at once, saved in two ways: it is in the books once', function (string $level, bool $hasDays): void {
    $payment = $this->pair->committed(function (): Payment {
        [$user, $person] = BookingFixtures::patient();

        return Pay::paid($user, Pay::booked($user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'))->id);
    });
    $read = fn (string $path, BankColumns $columns): Closure => fn (): int => app(ImportBankFile::class)->handle($this->finance, new BankFileOrder(
        gateway: 'practice', path: $path, name: 'january', columns: $columns, from: '2027-01-15', to: '2027-01-15', paidPaisa: 49_075))->row_count;
    $first = $read(Sheets::csv([['Tran ID', 'Amount', 'Fee', 'Date'], [$payment->tran_id, '500.00', '9.25', '15/01/2027']]), new BankColumns('Tran ID', 'Amount', 'Fee', 'Date'));
    $second = $read(Sheets::xlsx([['Tran ID', 'Amount', 'Fee', 'Date'], [$payment->tran_id, 500, 9.25, '2027-01-15']]), new BankColumns('Tran ID', 'Amount', 'Fee', $hasDays ? 'Date' : null));

    $answer = $this->pair->raceThenAgain($level, $first, $second);

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'bank_file_lines_all_known'])
        ->and($this->pair->on(fn (): array => [SettlementImport::query()->count(), SettlementRow::query()->count(), app(SharedBalances::class)->of('1000-bank')]))->toBe([1, 1, 491]);
})->with(RacePair::LEVELS)->with(['with its days' => true, 'without them' => false]);
