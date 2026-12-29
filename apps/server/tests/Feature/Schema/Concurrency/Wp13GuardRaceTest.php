<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Invoice;
use App\Modules\Payments\Models\InvoiceLine;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\RacePair;

/*
 * The walls of the database alone (migrations 013005 and 013010) with two connections that commit: raw rows, as a careless Action
 * would write them. Each side is right alone; only the two together break the rule, so the later one waits and is then refused.
 */

beforeEach(function (): void {
    Queue::fake();
    $this->pair = new RacePair;
});

afterEach(function (): void {
    $this->pair->down();
});

it('keeps one living basket for one booking', function (string $level): void {
    [$bookingId, $personId] = $this->pair->committed(function (): array {
        $basket = Checkout::factory()->create(['status' => 'cancelled']);

        return [$basket->purpose_id, $basket->person_id];
    });
    $new = fn (): string => Checkout::factory()->create(['purpose_id' => $bookingId, 'person_id' => $personId])->id;

    $answer = $this->pair->race($level, $new, $new);

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => '23505'])
        ->and($this->pair->on(fn (): int => Checkout::query()->where('purpose_id', $bookingId)->where('status', 'open')->count()))->toBe(1);
})->with(RacePair::LEVELS);

it('keeps one open attempt for one basket', function (string $level): void {
    $basketId = $this->pair->committed(fn (): string => Checkout::factory()->create()->id);
    $new = fn (): string => Payment::factory()->create(['checkout_id' => $basketId, 'tran_id' => 'T'.Str::random(20)])->id;

    $answer = $this->pair->raceThenAgain($level, $new, $new);

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => '23505'])
        ->and($this->pair->on(fn (): int => Payment::query()->where('checkout_id', $basketId)->count()))->toBe(1);
})->with(RacePair::LEVELS);

it('never gives more back than was paid, whether into the wallet or to the card', function (string $level, bool $firstToWallet): void {
    [$basketId, $paymentId] = $this->pair->committed(function (): array {
        $basket = Checkout::factory()->paid()->create();

        return [$basket->id, Payment::factory()->paid()->create(['checkout_id' => $basket->id])->id];
    });
    $give = fn (bool $toWallet): Closure => fn (): string => Refund::factory()->create(['checkout_id' => $basketId, 'payment_id' => $paymentId, 'amount_taka' => 300,
        'cash_taka' => $toWallet ? 0 : 300, 'wallet_taka' => $toWallet ? 300 : 0, 'destination' => $toWallet ? 'wallet' : 'original_method'])->id;

    $answer = $this->pair->raceThenAgain($level, $give($firstToWallet), $give(! $firstToWallet));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => '23514'])
        ->and($this->pair->on(fn (): int => (int) Refund::query()->where('checkout_id', $basketId)->sum('amount_taka')))->toBe(300);
})->with(RacePair::LEVELS)->with(['the wallet first' => true, 'the card first' => false]);

it('nets a due or puts it into a basket, never both', function (string $level, bool $nettedFirst): void {
    [$dueId, $basketId] = $this->pair->committed(function (): array {
        $due = PatientDue::factory()->create();

        return [$due->id, Checkout::factory()->create(['person_id' => $due->person_id, 'payer_user_id' => $due->payer_user_id])->id];
    });
    $net = fn (): int => PatientDue::query()->whereKey($dueId)->update(['netted_taka' => 40]);
    $take = fn (): int => PatientDue::query()->whereKey($dueId)->where('netted_taka', 0)->update(['in_checkout_id' => $basketId]);

    $answer = $nettedFirst ? $this->pair->raceThenAgain($level, $net, $take) : $this->pair->raceThenAgain($level, $take, $net);

    $due = $this->pair->on(fn (): PatientDue => PatientDue::query()->findOrFail($dueId));
    expect($answer['waited'])->toBeTrue()
        ->and([$due->netted_taka, $due->in_checkout_id])->toBe($nettedFirst ? [40, null] : [0, $basketId])
        ->and([$answer['value'], $answer['error']])->toBe($nettedFirst ? [0, null] : [null, '23514']);
})->with(RacePair::LEVELS)->with(['netted first' => true, 'in the basket first' => false]);

it('takes an agreement for a setting only in the transaction in which it was given', function (): void {
    [$ann, $ben] = $this->pair->committed(fn (): array => [User::factory()->create()->id, User::factory()->create()->id]);
    $change = fn (int $value): bool => DB::table('setting_changes')->insert(['key' => 'money.two_person_threshold_taka', 'scope_type' => 'global',
        'new_value' => (string) $value, 'version' => 1, 'changed_by' => $ben, 'effective_from' => now(), 'changed_at' => now()]);
    $agree = function (int $value) use ($ann, $ben): void {
        $asked = MoneyApproval::factory()->create(['kind' => 'setting_value', 'requested_by' => $ann, 'amount_taka' => $value,
            'payload' => ['key' => 'money.two_person_threshold_taka', 'value' => $value]]);
        $asked->forceFill(['status' => 'approved', 'decided_by' => $ben])->save();
    };

    $this->pair->committed(fn () => $agree(9000));
    expect(RacePair::outcome(fn () => $this->pair->committed(fn () => $change(9000)))['error'])->toBe('23514');

    $this->pair->committed(function () use ($agree, $change): void {
        $agree(8000);
        $change(8000);
    });
    expect($this->pair->on(fn () => DB::table('setting_changes')->where('key', 'money.two_person_threshold_taka')->where('changed_by', $ben)->pluck('new_value')->all()))->toBe(['8000']);
});

it('takes the lines of a paper only in the transaction that made it (N12)', function (): void {
    // A clock of the application says nothing about it: the database stamps the paper itself.
    $line = $this->pair->committed(fn (): InvoiceLine => InvoiceLine::factory()->create([
        'invoice_id' => Invoice::factory()->create(['created_at' => '2027-01-15 06:00:00+00'])->id]));
    $more = fn (): string => InvoiceLine::factory()->create(['invoice_id' => $line->invoice_id, 'sort' => 2])->id;

    expect(RacePair::outcome(fn () => $this->pair->committed($more))['error'])->toBe('23514')
        ->and($this->pair->on(fn (): int => InvoiceLine::query()->where('invoice_id', $line->invoice_id)->count()))->toBe(1);
});
