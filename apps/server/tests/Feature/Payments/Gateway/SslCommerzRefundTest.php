<?php

declare(strict_types=1);

use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Contracts\RefundOrder;
use App\Modules\Payments\Gateway\SslCommerzAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\SslCommerzFake as Bank;

uses(RefreshDatabase::class);

/*
 * Money goes back to the card (plan-WP-13 decision 24, as main changed it on 28 Dec 2026). "Success" of the call only says that the bank
 * took the request: the money is back when the later question says "refunded". "Refused" is said only when the bank says so: a wrong one
 * would send the money a second time.
 */

beforeEach(function (): void {
    Pay::boot();
    $this->bank = Bank::boot();
    $this->order = new RefundOrder('RTESTNUMBER000000000000000001', 'BANK1', 500);
    $this->bank->refund = ['APIConnect' => 'DONE', 'bank_tran_id' => 'BANK1', 'trans_id' => 'PTESTNUMBER', 'refund_ref_id' => '59bd63fea5455', 'status' => 'success', 'errorReason' => ''];
    $this->bank->refundState = ['APIConnect' => 'DONE', 'bank_tran_id' => 'BANK1', 'tran_id' => 'PTESTNUMBER', 'initiated_on' => '2027-01-15 12:00:00',
        'refunded_on' => '2027-01-17 12:00:00', 'status' => 'refunded', 'refund_ref_id' => '59bd63fea5455'];
    $this->send = fn (): array => (array) app(SslCommerzAccount::class)->gateway()->refund($this->order);
    $this->state = fn (?string $ref = '59bd63fea5455'): array => (array) app(SslCommerzAccount::class)->gateway()->refundState(new RefundOrder('R1', 'BANK1', 500, $ref));
    $this->why = function (Closure $call): string {
        try {
            $call();
        } catch (GatewayFailed $e) {
            return $e->why;
        }

        return 'an answer';
    };
});

it('sends the number of the bank, our number, the sum and a fixed word', function (): void {
    ($this->send)();
    expect($this->bank->calls[0]['fields'])->toBe(['bank_tran_id' => 'BANK1', 'refund_trans_id' => 'RTESTNUMBER000000000000000001', 'refund_amount' => '500.00', 'refund_remarks' => 'Refund',
        'format' => 'json', 'store_id' => Bank::STORE, 'store_passwd' => Bank::PASSWORD]);
});

it('reads what the bank did with it, and never says that the money is back', function (array $but, array $answer): void {
    $this->bank->refund = [...$this->bank->refund, ...$but];
    expect(($this->send)())->toBe($answer);
})->with([
    'taken' => [[], ['state' => 'processing', 'bankRef' => '59bd63fea5455']],
    'taken before' => [['status' => 'processing'], ['state' => 'processing', 'bankRef' => '59bd63fea5455']],
    'not taken' => [['status' => 'failed', 'refund_ref_id' => null, 'errorReason' => 'Insufficient balance'], ['state' => 'refused', 'bankRef' => null]],
]);

it('does not know what became of it, and never says refused, when the answer is not clear', function (string $what, mixed $value, string $why): void {
    match ($what) {
        'silent' => $this->bank->silent = ['refund'],
        'raw' => $this->bank->raw['refund'] = $value,
        default => $this->bank->refund[$what] = $value,
    };
    expect(($this->why)($this->send))->toBe($why)->and($this->bank->calls)->toHaveCount(1);
})->with([
    'no answer' => ['silent', null, 'no answer'],
    'an error' => ['raw', [502, ''], 'an answer 502'],
    'no JSON' => ['raw', [200, 'ok'], 'an answer that is no JSON'],
    'a new word' => ['status', 'queued', 'a refund with a new word'],
    'no word' => ['status', null, 'a refund with a new word'],
    'taken, but no number to ask with' => ['refund_ref_id', null, 'a refund without a number of the bank'],
    'a number that is none' => ['refund_ref_id', 'a b', 'a refund without a number of the bank'],
    'another payment' => ['bank_tran_id', 'BANK2', 'a refund of another payment'],
    'not let in' => ['APIConnect', 'FAILED', 'the store was not let in'],
    'nothing about the store' => ['APIConnect', null, 'the store was not let in'],
]);

it('asks later by the number the bank gave', function (string $word, string $state): void {
    $this->bank->refundState['status'] = $word;
    expect(($this->state)())->toBe(['state' => $state, 'bankRef' => '59bd63fea5455'])
        ->and($this->bank->calls[0]['fields'])->toBe(['refund_ref_id' => '59bd63fea5455', 'format' => 'json', 'store_id' => Bank::STORE, 'store_passwd' => Bank::PASSWORD]);
})->with([['refunded', 'done'], ['processing', 'processing']]);

it('does not know what "cancelled" means, and has a word of its own for it: a person must look', function (): void {
    // The page of the bank explains it with the sentence of "refunded". Called refused, it would send the money a second time.
    $this->bank->refundState['status'] = 'cancelled';
    expect(($this->why)($this->state))->toBe('refund_cancelled');
});

it('cannot ask without that number: the bank has no question by ours', function (): void {
    expect(($this->why)(fn () => ($this->state)(null)))->toBe('no number of the bank to ask with')->and($this->bank->calls)->toBe([]);
});

it('takes no answer about another refund, no new word, and none from a store that was not let in', function (): void {
    $this->bank->refundState['status'] = 'success';
    expect(($this->why)($this->state))->toBe('a refund with a new word');
    $this->bank->refundState['status'] = 'refunded';
    $this->bank->refundState['refund_ref_id'] = 'other';
    expect(($this->why)($this->state))->toBe('a refund of another payment');
    $this->bank->refundState = ['APIConnect' => 'FAILED'];
    expect(($this->why)($this->state))->toBe('the store was not let in');
});
