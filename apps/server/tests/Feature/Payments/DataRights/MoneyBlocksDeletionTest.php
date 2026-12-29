<?php

declare(strict_types=1);

use App\Core\DataRights\PersonDataRegistry;
use App\Modules\Accounts\Actions\DataRights\AcceptDeletion;
use App\Modules\Accounts\Support\DeletionRefused;
use App\Modules\Accounts\Support\StopReasons;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\Postings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PayFixtures as Pay;

/* An account with money in it is not deleted, and whoever asks reads how to get to zero (plan-WP-13 decision 48). */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    Pay::books();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    [$this->other, $this->otherPerson] = BookingFixtures::signedUp();
    /** The booking a due of the factory hangs on is over, so it holds nobody back. */
    $this->over = fn (): int => DB::table('bookings')->where('status', 'pending_payment')->update(['status' => 'expired', 'pay_by' => null]);
    /** The words for the person themselves, and for somebody else. */
    $this->words = fn (): array => array_map(fn (string $id): array => app(PersonDataRegistry::class)->blockersFor($id), [$this->person->id, $this->otherPerson->id]);
    /** @param 'person'|'payer'|'both' $as the part the person has in this basket; the other part is a stranger's */
    $this->basket = fn (string $as): Checkout => Checkout::factory()->paid()->create([...($as === 'payer' ? [] : ['person_id' => $this->person->id]), ...($as === 'person' ? [] : ['payer_user_id' => $this->user->id])]);
});

it('stays while money is in the wallet, free or put aside for a payment', function (): void {
    expect(($this->words)())->toBe([[], []]);
    Pay::wallet($this->user->id, 300);
    expect(($this->words)())->toBe([['wallet_balance'], []]);
    app(Postings::class)->walletHeld((string) Str::uuid7(), $this->user->id, 300);
    expect(($this->words)())->toBe([['wallet_balance'], []]);
});

it('stays while something is to be paid, for them or by them', function (string $as): void {
    $due = PatientDue::factory()->create([...($as === 'payer' ? [] : ['person_id' => $this->person->id]), 'payer_user_id' => $as === 'person' ? $this->other->id : $this->user->id]);
    ($this->over)();
    expect(($this->words)())->toBe([['open_due'], $as === 'person' ? ['open_due'] : []]);

    $due->update(['status' => 'waived', 'waived_by' => $this->other->id, 'waive_reason' => 'It was our mistake']);
    expect(($this->words)())->toBe([[], []]);
})->with(['person', 'payer', 'both']);

it('stays while a payment has no end', function (string $status, bool $stays, string $as): void {
    $basket = ($this->basket)($as);
    Payment::factory()->create(['checkout_id' => $basket->id, 'status' => $status, 'amount_taka' => $basket->total_taka,
        ...($status === 'on_hold' ? ['hold_reason' => 'risk', 'confirmed_paisa' => $basket->total_taka * 100, 'gateway_bank_tran_id' => 'B-1', 'validated_at' => $this->clock->now()] : [])]);

    expect(($this->words)())->toBe([$stays ? ['money_under_way'] : [], []]);
})->with(['initiated' => ['initiated', true], 'pending' => ['pending', true], 'held' => ['on_hold', true], 'failed' => ['failed', false], 'cancelled' => ['cancelled', false]])->with(['person', 'payer']);

it('stays while money came for nothing and has no refund yet', function (): void {
    $clock = Pay::boot();
    $slot = BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-18 09:00');
    $booking = Pay::booked($this->user, $this->person->id, $slot);
    $id = (string) Pay::start($this->user, $booking->id)->paymentId;
    Pay::press($id, PracticeButton::Late);
    Pay::runOut($clock, $booking);
    [$third, $thirdPerson] = BookingFixtures::signedUp();
    Pay::booked($third, $thirdPerson->id, $slot);
    $clock->advance('2 minutes');

    expect(Pay::check($id)->unused_reason)->toBe('too_late')->and(Refund::query()->count())->toBe(0)->and(($this->words)())->toBe([['money_under_way'], []]);
});

it('stays while a refund has no end', function (string $status, bool $stays, string $as): void {
    $basket = ($this->basket)($as);
    $payment = Payment::factory()->paid()->create(['checkout_id' => $basket->id, 'amount_taka' => $basket->total_taka]);
    Refund::factory()->walkedTo($status)->create(['checkout_id' => $basket->id, 'payment_id' => $payment->id, 'completed_at' => $status === 'succeeded' ? $this->clock->now() : null]);

    expect(($this->words)())->toBe([$stays ? ['money_under_way'] : [], []]);
})->with([['requested', true], ['approved', true], ['initiated', true], ['succeeded', false], ['rejected', false], ['failed', true]])->with(['person', 'payer']);

it('stays while the last try of a refund failed, and not for one that was tried again and arrived', function (): void {
    $basket = ($this->basket)('both');
    $payment = Payment::factory()->paid()->create(['checkout_id' => $basket->id, 'amount_taka' => $basket->total_taka]);
    $try = fn (string $status, array $more = []): Refund => Refund::factory()->walkedTo($status)->create(['checkout_id' => $basket->id, 'payment_id' => $payment->id, 'completed_at' => $status === 'succeeded' ? $this->clock->now() : null, ...$more]);
    $first = $try('failed');
    expect(($this->words)())->toBe([['money_under_way'], []]);

    $second = $try('failed', ['retry_of_id' => $first->id]);
    expect(($this->words)())->toBe([['money_under_way'], []]);
    $try('succeeded', ['retry_of_id' => $second->id]);
    expect(($this->words)())->toBe([[], []]);
});

it('stays while money that came for nothing has only a refund that will not come', function (string $status): void {
    $basket = ($this->basket)('both');
    $payment = Payment::factory()->paid()->create(['checkout_id' => $basket->id, 'amount_taka' => $basket->total_taka, 'late_after_hold' => true, 'unused_reason' => 'too_late']);
    $payment->update(['unused_entry_id' => app(Postings::class)->moneyUnused($payment->id, app(GatewayBinding::class)->for($payment->gateway)->clearingAccount(), $basket->total_taka)]);
    Refund::factory()->walkedTo($status)->create(['checkout_id' => $basket->id, 'payment_id' => $payment->id]);

    expect(($this->words)())->toBe([['money_under_way'], []]);
})->with(['rejected', 'failed']);

// Between the cancel and SettleBookingDebts there is no refund yet. The same line holds the office's refund whose rows are rejected and
// asked again: that is one transaction, and until somebody says yes or no the booking is not settled.
it('stays while a cancelled booking has money to give back and no refund yet', function (string $as): void {
    Pay::boot();
    Queue::fake();
    $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-18 09:00'));
    $id = (string) Pay::start($this->user, $booking->id)->paymentId;
    if ($as === 'payer') {
        DB::table('checkouts')->update(['payer_user_id' => $this->other->id]);
    }
    Pay::press($id);
    expect(Pay::check($id)->status)->toBe('paid');
    MyBookingFixtures::cancel($this->user, $booking->id, 10000, 'original_method');
    expect(Refund::query()->count())->toBe(0)->and(($this->words)())->toBe([['money_under_way'], $as === 'payer' ? ['money_under_way'] : []]);

    app()->forgetScopedInstances();
    expect(app(SettleBookingDebts::class)->handle($booking->id))->toBeTrue();
    Refund::query()->sole()->update(['status' => 'initiated', 'gateway_refund_no' => 'R1']);
    Refund::query()->sole()->update(['status' => 'succeeded', 'to_send_taka' => 0, 'completed_at' => $this->clock->now()]);
    expect(($this->words)())->toBe([[], []]);
})->with(['person', 'payer']);

it('stays while a second person has to answer about their money', function (): void {
    $asked = MoneyApproval::factory()->create(['beneficiary_user_id' => $this->user->id]);
    expect(($this->words)())->toBe([['money_under_way'], []]);
    $asked->update(['status' => 'expired', 'decided_at' => $this->clock->now()]);
    expect(($this->words)())->toBe([[], []]);
});

it('is refused with a sentence that says how to get to zero, and taken at zero', function (): void {
    DeletionFixtures::everythingIsBuilt();
    $admin = AccessFixtures::staff(['ADM'], 'Admin One');
    $due = PatientDue::factory()->create(['person_id' => $this->person->id, 'payer_user_id' => $this->user->id]);
    ($this->over)();
    $request = DeletionFixtures::asked($this->person, $this->user);
    $accept = function () use ($admin, $request): DeletionRefused|string {
        app()->forgetScopedInstances();
        DeletionFixtures::steppedUp();
        try {
            return app(AcceptDeletion::class)->handle($admin, $request->id, substr((string) $this->user->phone_enc, -3))->status;
        } catch (DeletionRefused $refused) {
            return $refused;
        }
    };

    $refused = $accept();
    expect($refused)->toBeInstanceOf(DeletionRefused::class)->and($refused->problem)->toBe('erasure_blocked');
    $due->update(['status' => 'waived', 'waived_by' => $admin->id, 'waive_reason' => 'It was our mistake']);
    expect($accept())->toBe('switched_off');
});

it('has a sentence of its own for each word, in both languages', function (string $locale): void {
    app()->setLocale($locale);
    $other = StopReasons::sentence('a word nobody knows');
    $all = array_map(StopReasons::sentence(...), ['wallet_balance', 'open_due', 'money_under_way']);

    expect(array_unique([...$all, $other]))->toHaveCount(4)->each->not->toContain('accounts_deletion.');
})->with(['en', 'bn']);
