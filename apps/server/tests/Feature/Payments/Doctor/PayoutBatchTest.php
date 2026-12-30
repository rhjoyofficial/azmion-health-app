<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Payments\Actions\Approvals\DecideApproval;
use App\Modules\Payments\Actions\Payouts\ApproveBatch;
use App\Modules\Payments\Actions\Payouts\CancelBatch;
use App\Modules\Payments\Actions\Payouts\ItemFailed;
use App\Modules\Payments\Actions\Payouts\MakeBatch;
use App\Modules\Payments\Actions\Payouts\PayItem;
use App\Modules\Payments\Contracts\PayoutAccount;
use App\Modules\Payments\Models\PayoutHold;
use App\Modules\Payments\Models\PayoutItem;
use App\Modules\Payments\Models\PayoutRun;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\DoctorMoneyFixtures as Earn;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;

/*
 * From approved requests to the bank (plan-WP-13 decision 40, RT-10): one person makes the batch, another approves it, neither gets money from it;
 * each item ends as paid with its reference, or as failed with a second person.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->maker, $this->approver, $this->third] = [OfficeFixtures::office(['FIN'], 'Finance One'), OfficeFixtures::office(['FIN'], 'Finance Two'), OfficeFixtures::office(['ADM'], 'Admin Three')];
    [$this->one, $this->two] = [Earn::doctor(3000), Earn::doctor(2000)];
    $this->requests = [Earn::approved($this->maker, $this->one, 2500), Earn::approved($this->maker, $this->two, 1500)];
    $this->call = function (string $action, mixed ...$with): void {
        app()->forgetScopedInstances();
        app($action)->handle(...$with);
        Pay::commitChecks();
    };
    $this->problem = fn (string $action, mixed ...$with): string => Pay::problem(fn () => ($this->call)($action, ...$with))->problem;
});

// Why a doctor may not be paid: the word, and what happened.
dataset('payout stops', [
    'the payouts are stopped' => ['payout_on_hold', fn (string $doctor) => PayoutHold::factory()->create(['doctor_id' => $doctor])],
    'the account is new' => ['payout_account_new', fn (string $doctor) => Earn::account($doctor, daysAgo: 1)],
    'there is no account' => ['payout_no_account', fn (string $doctor) => DB::table('doctors')->where('id', $doctor)->update(['payout_account_enc' => null])],
    'a refund took more than was left' => ['payout_below_zero', fn (string $doctor) => Earn::ready($doctor, -501)],
]);

it('makes a draft with the accounts as they are now, and moves nothing in the books', function (): void {
    $run = Earn::batch($this->maker, ...$this->requests);
    $item = PayoutItem::query()->where('doctor_id', $this->one)->sole();

    expect($run->only(['status', 'created_by', 'total_taka']))->toBe(['status' => 'draft', 'created_by' => $this->maker->id, 'total_taka' => 4000])
        ->and($item->only(['amount_taka', 'method', 'status', 'account_last4']))->toBe(['amount_taka' => 2500, 'method' => 'bank', 'status' => 'pending', 'account_last4' => '0123'])
        ->and(PayoutAccount::read($item->account_enc)?->number)->toBe(Earn::NUMBER)
        ->and((string) DB::table('payout_items')->where('id', $item->id)->value('account_enc'))->not->toContain(Earn::NUMBER)
        ->and($item->toArray())->not->toHaveKey('account_enc')
        ->and(Earn::status($this->requests[0]))->toBe('in_payout')->and(Earn::books($this->one))->toBe([0, 500, 2500]);
});

it('takes approved requests only, each once', function (): void {
    $asked = Earn::ask(Earn::doctor(1000), 1000);
    expect(($this->problem)(MakeBatch::class, $this->maker, [$this->requests[0]->id, $asked->id], '2027-01-18'))->toBe('withdrawal_moved')
        ->and(($this->problem)(MakeBatch::class, $this->maker, [], '2027-01-18'))->toBe('batch_empty');

    Earn::batch($this->maker, $this->requests[0]);

    expect(($this->problem)(MakeBatch::class, $this->maker, [$this->requests[0]->id], '2027-01-18'))->toBe('withdrawal_moved')->and(PayoutRun::query()->count())->toBe(1);
});

it('makes no batch with a doctor who may not be paid', function (string $problem, Closure $happens): void {
    $happens($this->one);

    expect(($this->problem)(MakeBatch::class, $this->maker, [$this->requests[0]->id, $this->requests[1]->id], '2027-01-18'))->toBe($problem)->and(PayoutRun::query()->exists())->toBeFalse();
})->with('payout stops');

it('asks everything again at the approval', function (string $problem, Closure $happens): void {
    $run = Earn::batch($this->maker, ...$this->requests);
    $happens($this->one);

    expect(($this->problem)(ApproveBatch::class, $this->approver, $run->id))->toBe($problem)->and($run->refresh()->status)->toBe('draft');
})->with('payout stops');

it('counts the 48 hours of a new account to the second', function (): void {
    Earn::account($this->one, daysAgo: 0);
    $this->clock->set('2027-01-17 05:59:59');
    expect(($this->problem)(MakeBatch::class, $this->maker, [$this->requests[0]->id], '2027-01-18'))->toBe('payout_account_new');

    $this->clock->set('2027-01-17 06:00:00');
    expect(Earn::batch($this->maker, $this->requests[0])->total_taka)->toBe(2500);
});

it('is not approved when a doctor has another account by now, also after the waiting time of the new one', function (string $when): void {
    $run = Earn::batch($this->maker, ...$this->requests);
    Earn::account($this->one, '9999999999', daysAgo: 0);
    $this->clock->advance($when);

    $refused = Pay::problem(fn () => ($this->call)(ApproveBatch::class, $this->approver, $run->id));
    expect($refused->problem)->toBe('batch_account_changed')->and($refused->facts['doctor'] ?? null)->not->toBeEmpty()->and($run->refresh()->status)->toBe('draft');
})->with(['at once' => '1 minute', 'after the waiting time' => '10 days']);

it('goes to the new account when the batch is cancelled and made anew', function (): void {
    $run = Earn::batch($this->maker, $this->requests[0]);
    Earn::account($this->one, '9999999999', daysAgo: 0);
    $this->clock->advance('10 days');
    ($this->call)(CancelBatch::class, $this->maker, $run->id);

    $item = Earn::sent($this->maker, $this->approver, $this->requests[0]->refresh());
    expect(PayoutAccount::read($item->account_enc)?->number)->toBe('9999999999');
});

it('is approved when the doctor typed the same account again', function (): void {
    $run = Earn::batch($this->maker, ...$this->requests);
    // The encrypted text is another one, the account is not.
    Earn::account($this->one, daysAgo: 0);
    $this->clock->advance('10 days');
    ($this->call)(ApproveBatch::class, $this->approver, $run->id);

    expect($run->refresh()->status)->toBe('approved');
});

it('keeps the account of the batch when the doctor changes it afterwards', function (): void {
    $item = Earn::sent($this->maker, $this->approver, $this->requests[0]);
    Earn::account($this->one, '9999999999');

    expect(PayoutAccount::read($item->refresh()->account_enc)?->number)->toBe(Earn::NUMBER);
});

it('needs two people, by login and by phone', function (): void {
    $run = Earn::batch($this->maker, ...$this->requests);
    expect(($this->problem)(ApproveBatch::class, $this->maker, $run->id))->toBe('batch_same_person');
    // Two logins of one kind cannot have one number, a login of another kind can.
    $twin = User::factory()->withPhone()->create(['account_kind' => 'doctor']);
    Pay::samePhone($twin, $this->maker);
    expect(($this->problem)(ApproveBatch::class, $twin, $run->id))->toBe('batch_same_person');

    ($this->call)(ApproveBatch::class, $this->approver, $run->id);

    expect($run->refresh()->only(['status', 'approved_by']))->toBe(['status' => 'approved', 'approved_by' => $this->approver->id])
        ->and(($this->problem)(ApproveBatch::class, $this->approver, $run->id))->toBe('batch_moved');
});

it('lets nobody make, approve or mark a batch in which their own money sits', function (): void {
    Pay::samePhone($this->third, Earn::login($this->one));
    expect(($this->problem)(MakeBatch::class, $this->third, [$this->requests[0]->id], '2027-01-18'))->toBe('own_money');

    $run = Earn::batch($this->maker, ...$this->requests);
    expect(($this->problem)(ApproveBatch::class, $this->third, $run->id))->toBe('own_money');

    ($this->call)(ApproveBatch::class, $this->approver, $run->id);
    $item = PayoutItem::query()->where('doctor_id', $this->one)->sole();
    expect(($this->problem)(PayItem::class, $this->third, $item->id, 'BANK-1'))->toBe('own_money')
        ->and(Pay::problem(fn () => app(ItemFailed::class)->ask($this->third, $item->id, 'failed', 'The bank refused it'))->problem)->toBe('own_money');
});

it('pays each item with its reference, and the batch is over with the last one', function (): void {
    $run = Earn::batch($this->maker, ...$this->requests);
    [$first, $second] = [PayoutItem::query()->where('doctor_id', $this->one)->sole(), PayoutItem::query()->where('doctor_id', $this->two)->sole()];
    expect(($this->problem)(PayItem::class, $this->maker, $first->id, 'BANK-1'))->toBe('item_moved');
    ($this->call)(ApproveBatch::class, $this->approver, $run->id);

    expect(($this->problem)(PayItem::class, $this->maker, $first->id, '  '))->toBe('reference_missing');
    ($this->call)(PayItem::class, $this->maker, $first->id, ' BANK-1 ');

    expect($first->refresh()->only(['status', 'reference', 'marked_by']))->toBe(['status' => 'paid', 'reference' => 'BANK-1', 'marked_by' => $this->maker->id])
        ->and(Earn::books($this->one))->toBe([0, 500, 0])->and(Earn::status($this->requests[0]))->toBe('paid')->and($run->refresh()->status)->toBe('approved')
        ->and(($this->problem)(PayItem::class, $this->maker, $first->id, 'BANK-1'))->toBe('item_moved');

    ($this->call)(PayItem::class, $this->maker, $second->id, 'BANK-2');
    expect($run->refresh()->status)->toBe('paid')->and($run->paid_at)->not->toBeNull();
});

it('marks an item as failed with a second person, and the money is ready again', function (): void {
    $item = Earn::sent($this->maker, $this->approver, $this->requests[0]);
    $asked = app(ItemFailed::class)->ask($this->maker, $item->id, 'failed', 'The bank refused the number');
    expect(Pay::problem(fn () => app(ItemFailed::class)->ask($this->approver, $item->id, 'failed', 'The bank refused the number'))->problem)->toBe('waits_already')
        ->and(($this->problem)(DecideApproval::class, $this->maker, $asked->id, true))->toBe('second_person_same')
        ->and(Earn::books($this->one))->toBe([0, 500, 2500]);

    ($this->call)(DecideApproval::class, $this->approver, $asked->id, true);

    expect($item->refresh()->status)->toBe('failed')->and(Earn::status($this->requests[0]))->toBe('failed')->and(Earn::books($this->one))->toBe([0, 3000, 0])
        ->and(PayoutRun::query()->sole()->status)->toBe('paid')->and(Earn::ask($this->one, 3000)->status)->toBe('requested');
});

it('takes an admin as the second person of finance, who cannot say it first', function (): void {
    $item = Earn::sent($this->maker, $this->approver, $this->requests[0]);
    expect(fn () => app(ItemFailed::class)->ask($this->third, $item->id, 'failed', 'The bank refused the number'))->toThrow(AuthorizationException::class);
    $asked = app(ItemFailed::class)->ask($this->maker, $item->id, 'failed', 'The bank refused the number');
    app()->forgetScopedInstances();
    expect(fn () => app(DecideApproval::class)->handle(OfficeFixtures::office(['OPS'], 'Desk Office'), $asked->id, true))->toThrow(NotFoundHttpException::class);

    ($this->call)(DecideApproval::class, $this->third, $asked->id, true);

    expect($item->refresh()->status)->toBe('failed')->and($item->marked_by)->toBe($this->third->id);
});

it('leaves an item alone when the second person says no', function (): void {
    $item = Earn::sent($this->maker, $this->approver, $this->requests[0]);
    $asked = app(ItemFailed::class)->ask($this->maker, $item->id, 'failed', 'The bank refused the number');

    ($this->call)(DecideApproval::class, $this->approver, $asked->id, false);

    expect($item->refresh()->status)->toBe('pending')->and(Earn::books($this->one))->toBe([0, 500, 2500]);
});

it('does not fail an item that was paid while the question waited', function (): void {
    $item = Earn::sent($this->maker, $this->approver, $this->requests[0]);
    $asked = app(ItemFailed::class)->ask($this->maker, $item->id, 'failed', 'The bank refused the number');
    ($this->call)(PayItem::class, $this->maker, $item->id, 'BANK-9');

    expect(($this->problem)(DecideApproval::class, $this->approver, $asked->id, true))->toBe('nothing_waits')->and(Earn::books($this->one))->toBe([0, 500, 0]);
});

it('takes back a paid item that the bank sent back, once', function (): void {
    $item = Earn::sent($this->maker, $this->approver, $this->requests[0]);
    expect(Pay::problem(fn () => app(ItemFailed::class)->ask($this->maker, $item->id, 'returned', 'It came back today'))->problem)->toBe('item_moved');
    ($this->call)(PayItem::class, $this->maker, $item->id, 'BANK-9');
    $asked = app(ItemFailed::class)->ask($this->maker, $item->id, 'returned', 'It came back today');
    ($this->call)(DecideApproval::class, $this->approver, $asked->id, true);

    expect($item->refresh()->status)->toBe('paid')->and($item->returned_at)->not->toBeNull()->and($item->return_entry_id)->not->toBeNull()
        ->and(Earn::books($this->one))->toBe([0, 3000, 0])
        ->and(Pay::problem(fn () => app(ItemFailed::class)->ask($this->maker, $item->id, 'returned', 'It came back today'))->problem)->toBe('item_moved');
});

it('drops a draft: its requests are approved as before and go into the next batch', function (): void {
    $run = Earn::batch($this->maker, ...$this->requests);
    ($this->call)(CancelBatch::class, $this->maker, $run->id);

    expect($run->refresh()->only(['status', 'total_taka']))->toBe(['status' => 'cancelled', 'total_taka' => 0])->and(PayoutItem::query()->exists())->toBeFalse()
        ->and(Earn::status($this->requests[0]))->toBe('approved')->and(Earn::books($this->one))->toBe([0, 500, 2500])
        ->and(DB::table('audit_logs')->where('action', 'payout_item.dropped')->count())->toBe(2)
        ->and(Earn::batch($this->maker, ...$this->requests)->total_taka)->toBe(4000);
});

it('does not drop an approved batch', function (): void {
    $item = Earn::sent($this->maker, $this->approver, $this->requests[0]);

    expect(($this->problem)(CancelBatch::class, $this->maker, $item->payout_run_id))->toBe('batch_moved');
});
