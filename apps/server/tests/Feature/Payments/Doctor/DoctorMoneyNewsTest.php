<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Payments\Actions\Approvals\DecideApproval;
use App\Modules\Payments\Actions\Bank\CompareSums;
use App\Modules\Payments\Actions\Payouts\ItemFailed;
use App\Modules\Payments\Actions\Payouts\LiftPayoutHold;
use App\Modules\Payments\Actions\Payouts\PayItem;
use App\Modules\Payments\Actions\Payouts\StopPayouts;
use App\Modules\Payments\Actions\Withdrawals\DecideWithdrawal;
use App\Modules\Payments\Http\Support\WaitingRows;
use App\Modules\Payments\Jobs\PayShiftJob;
use App\Modules\Payments\Jobs\ReleaseEarningsJob;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Support\Postings;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DoctorMoneyFixtures as Earn;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;

/* Who hears of the money of a doctor, what waits for a second person, and what the night looks at (plan-WP-13 decisions 42, 44 and 49). */

beforeEach(function (): void {
    Pay::boot();
    (new NotificationTemplateSeeder)->run();
    [$this->one, $this->two] = [OfficeFixtures::office(['FIN'], 'Finance One'), OfficeFixtures::office(['FIN'], 'Finance Two')];
    $this->doctor = Earn::doctor(3000);
    $this->news = fn (User $to): array => Notification::query()->where('user_id', $to->id)->orderBy('created_at')->orderBy('id')->pluck('template_key')->all();
});

it('tells finance that a request waits, and the doctor each step once', function (): void {
    $request = Earn::approved($this->one, $this->doctor, 1000);
    expect(($this->news)($this->two))->toBe(['money.finance_request'])->and(($this->news)(Earn::login($this->doctor)))->toBe(['doctor.withdrawal_approved']);

    $item = Earn::sent($this->one, $this->two, $request);
    app(PayItem::class)->handle($this->one, $item->id, 'BANK-1');
    expect(($this->news)(Earn::login($this->doctor)))->toBe(['doctor.withdrawal_approved', 'doctor.withdrawal_paid']);

    $asked = app(ItemFailed::class)->ask($this->one, $item->id, 'returned', 'It came back today');
    app(DecideApproval::class)->handle($this->two, $asked->id, true);
    expect(($this->news)(Earn::login($this->doctor)))->toBe(['doctor.withdrawal_approved', 'doctor.withdrawal_paid', 'doctor.withdrawal_failed'])
        ->and(Notification::query()->where('user_id', Earn::login($this->doctor)->id)->pluck('person_id')->filter()->all())->toBe([]);
});

it('tells the doctor that a request came back', function (): void {
    $request = Earn::ask($this->doctor, 1000);
    app(DecideWithdrawal::class)->reject($this->one, $request->id, 'The name of the account is not yours.');

    expect(($this->news)(Earn::login($this->doctor)))->toBe(['doctor.withdrawal_refused']);
});

it('shows on the pages of finance what waits about a payout, and who may answer it', function (): void {
    $item = Earn::sent($this->one, $this->two, Earn::approved($this->one, $this->doctor, 1000));
    app(ItemFailed::class)->ask($this->one, $item->id, 'failed', 'The bank refused the number');
    app(StopPayouts::class)->byHand($this->one, $this->doctor, 'A strange call came in');
    app(LiftPayoutHold::class)->ask($this->one, $this->doctor, 'I spoke to the doctor on the phone');
    $rows = fn (User $viewer): array => array_map(static fn (array $row): array => [$row['asks'], $row['amountTaka'], $row['whyNot']], app(WaitingRows::class)->list($viewer)['rows']);

    expect($rows($this->one))->toBe([['item_failed', 1000, 'asked_yourself'], ['payout_hold_lift', null, 'asked_yourself']])
        ->and($rows($this->two))->toBe([['item_failed', 1000, null], ['payout_hold_lift', null, null]]);

    Pay::samePhone($this->two, Earn::login($this->doctor));
    expect($rows($this->two))->toBe([['item_failed', 1000, 'own_side'], ['payout_hold_lift', null, 'own_side']]);
});

it('finds in the night money of a withdrawal that no request explains', function (): void {
    Earn::approved($this->one, $this->doctor, 1000);
    app()->forgetScopedInstances();
    app(CompareSums::class)->handle();
    // The ready money came from nowhere in these tests; the list of the withdrawals agrees.
    $account = DB::table('ledger_accounts')->where('code', '2120-doctor-payable-in-payout')->value('id');
    expect(MoneyDifference::query()->where('ledger_account_id', $account)->exists())->toBeFalse();

    app(Postings::class)->withdrawalApproved((string) Str::uuid7(), $this->doctor, 100);
    app(CompareSums::class)->handle();

    expect(MoneyDifference::query()->where('ledger_account_id', $account)->sole()->only(['kind', 'status']))->toBe(['kind' => 'ledger', 'status' => 'open']);
});

it('runs both jobs every day', function (): void {
    $names = collect(app(Schedule::class)->events())->map(fn ($event): string => (string) $event->description);

    expect($names->filter(fn (string $name): bool => $name === ReleaseEarningsJob::class))->toHaveCount(1)
        ->and($names->filter(fn (string $name): bool => $name === PayShiftJob::class))->toHaveCount(1);
});
