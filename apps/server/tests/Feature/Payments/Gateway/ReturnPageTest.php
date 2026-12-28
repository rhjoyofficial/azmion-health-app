<?php

declare(strict_types=1);

use App\Modules\Payments\Jobs\CheckPaymentJob;
use App\Modules\Payments\Models\PaymentEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\SslCommerzFake as Bank;

uses(RefreshDatabase::class);

/*
 * T5 and T6 of plan-WP-13: the browser of a payer comes back from the page of the bank, without our cookie. It proves nothing. One row in
 * the diary, and on to our own waiting page, which asks who is there.
 */

beforeEach(function (): void {
    Pay::boot();
    $this->bank = Bank::boot();
    $this->payment = Bank::payment();
    Queue::fake();
    $this->back = fn (string $result, array $body, string $method = 'POST'): TestResponse => $method === 'GET'
        ? $this->get("/payments/sslcommerz/return/{$result}?".http_build_query($body))
        : $this->call('POST', "/payments/sslcommerz/return/{$result}", server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], content: http_build_query($body));
    $this->wait = config('app.url').'/app/payments/'.$this->payment->id.'/wait';
});

it('leads to the waiting page and changes nothing, whatever it says', function (string $result, string $method): void {
    ($this->back)($result, Bank::notice($this->payment->tran_id), $method)->assertStatus(303)->assertHeader('Location', $this->wait)
        ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer')->assertCookieMissing(config('session.cookie'));

    expect($this->payment->refresh()->status)->toBe('pending')->and($this->bank->calls)->toBe([]);
    Queue::assertNotPushed(CheckPaymentJob::class);
    $row = PaymentEvent::query()->sole();
    expect([$row->payment_id, $row->source, $row->signature_ok, array_keys($row->payload)])->toBe([$this->payment->id, 'return_url', null, ['sealed']]);
})->with(['success', 'fail', 'cancel'])->with(['POST', 'GET']);

it('goes to our own pages only, whatever address stands in the call', function (): void {
    $evil = ['tran_id' => $this->payment->tran_id, 'redirect' => 'https://evil.test', 'url' => 'https://evil.test', 'success_url' => 'https://evil.test'];
    ($this->back)('success', $evil)->assertHeader('Location', $this->wait);
    $this->withHeaders(['X-Forwarded-Host' => 'evil.test'])->get('/payments/sslcommerz/return/success?'.http_build_query($evil))->assertHeader('Location', $this->wait);
});

it('leads to the list of payments when the number is not ours, and writes no row', function (mixed $body): void {
    ($this->back)('success', $body)->assertStatus(303)->assertHeader('Location', config('app.url').'/app/payments');
    expect(PaymentEvent::query()->count())->toBe(0);
})->with([[[]], [['tran_id' => 'PNOBODY']], [['tran_id' => ['x']]], [['tran_id' => str_repeat('x', 17_000)]]]);

it('knows three answers and no other', function (): void {
    $this->withoutVite()->get('/payments/sslcommerz/return/paid')->assertNotFound();
});

it('keeps a small diary when somebody comes back again and again', function (): void {
    foreach (range(1, 55) as $ignored) {
        ($this->back)('success', ['tran_id' => $this->payment->tran_id])->assertStatus(303);
    }
    expect(PaymentEvent::query()->count())->toBe(50);
});
