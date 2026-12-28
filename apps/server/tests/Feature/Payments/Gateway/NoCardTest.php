<?php

declare(strict_types=1);

use App\Modules\Payments\Gateway\PaymentDiary;
use App\Modules\Payments\Jobs\CheckPaymentJob;
use App\Modules\Payments\Models\PaymentEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\SslCommerzFake as Bank;

uses(RefreshDatabase::class);

/*
 * T18, T19 and T20 of plan-WP-13: no card, no name of its holder, no health word and no password of the store is stored or logged, on any
 * way through the gateway. The whole database and everything that was logged are searched.
 */

beforeEach(function (): void {
    Pay::boot();
    Queue::fake([CheckPaymentJob::class]);
    $this->bank = Bank::boot();
    [$this->user, $person] = BookingFixtures::signedUp();
    $booking = Pay::booked($this->user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $this->logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $line): void {
        $this->logged[] = $line->message.' '.json_encode($line->context, JSON_PARTIAL_OUTPUT_ON_ERROR).' '.(isset($line->context['exception']) ? (string) $line->context['exception'] : '');
    });
    $this->start = fn (): string => (string) Pay::start($this->user, $booking->id)->paymentId;
    $this->tell = fn (array $body) => $this->call('POST', '/webhooks/sslcommerz/ipn', server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], content: http_build_query($body));
    /** Everything these tables hold, the diary opened. */
    $this->stored = function (): string {
        $text = '';
        foreach (['payments', 'payment_events', 'checkouts', 'audit_logs', 'money_differences', 'notifications', 'failed_jobs'] as $table) {
            $text .= DB::table($table)->get()->toJson(JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return $text.json_encode(PaymentEvent::query()->get()->map(fn (PaymentEvent $row): array => app(PaymentDiary::class)->read($row))->all(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    };
    $this->secrets = [Bank::CARD, '418117', 'X6675', Bank::HOLDER, 'KARIM', 'TRUST BANK', 'Brac', '01711111111', Bank::PASSWORD, rawurlencode(Bank::PASSWORD), urlencode(Bank::PASSWORD), md5(Bank::PASSWORD), 'geheim'];
});

it('keeps of a notice only the fixed list, and seals it', function (): void {
    $tranId = Bank::payment()->tran_id;
    ($this->tell)(Bank::notice($tranId))->assertOk();
    $row = PaymentEvent::query()->sole();

    expect(array_keys($row->payload))->toBe(['sealed'])->and($row->payload['sealed'])->not->toContain($tranId)
        ->and(app(PaymentDiary::class)->read($row))->toBe(['status' => 'VALID', 'tran_id' => $tranId, 'val_id' => '2701151205001VaLiD0000000000', 'bank_tran_id' => '2701151205001BaNk0000000000',
            'amount' => '500.00', 'store_amount' => '487.5', 'currency' => 'BDT', 'currency_type' => 'BDT', 'currency_amount' => '500.00', 'risk_level' => '0', 'card_brand' => 'VISA', 'tran_date' => '2027-01-15 12:05:00']);
});

it('keeps of a notice without a right signature only which payment and which state it names', function (): void {
    $tranId = Bank::payment()->tran_id;
    ($this->tell)(Bank::notice($tranId, ['bank_tran_id' => '4181170000006675', 'val_id' => '4181170000006675'], 'wrong'))->assertOk();
    expect(app(PaymentDiary::class)->read(PaymentEvent::query()->sole()))->toBe(['status' => 'VALID', 'tran_id' => $tranId]);
});

it('keeps no value that has another shape than its field', function (): void {
    $tranId = Bank::payment()->tran_id;
    ($this->tell)(Bank::notice($tranId, ['status' => 'Rahima has fever', 'amount' => '418117 6675', 'tran_date' => 'KARIM', 'card_brand' => 'KARIM', 'currency' => 'fever', 'bank_tran_id' => 'KARIM ABDUL']))->assertOk();
    expect(array_keys(app(PaymentDiary::class)->read(PaymentEvent::query()->sole())))->toBe(['tran_id', 'val_id', 'store_amount', 'currency_type', 'currency_amount', 'risk_level']);
});

it('stores and logs none of it on the way of a paid payment', function (): void {
    $id = ($this->start)();
    $tranId = (string) DB::table('payments')->value('tran_id');
    $this->bank->tries[$tranId] = [Bank::notPaid($tranId), Bank::paid($tranId)];
    ($this->tell)(Bank::notice($tranId))->assertOk();
    $this->call('POST', '/payments/sslcommerz/return/success', server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], content: http_build_query(Bank::notice($tranId)))->assertStatus(303);
    app()->call([new CheckPaymentJob($id), 'handle']);

    $all = ($this->stored)().implode("\n", $this->logged);
    expect(DB::table('payments')->value('status'))->toBe('paid')->and($all)->toContain('VISA');
    foreach ($this->secrets as $secret) {
        expect(str_contains($all, $secret))->toBeFalse("found: {$secret}");
    }
});

it('StorePassword: no failure of the bank carries the password or an address into a log, an answer or an exception', function (string $kind, ?array $raw): void {
    $id = null;
    if ($kind === 'ask') {
        $id = ($this->start)();
    }
    $raw === null ? $this->bank->silent = [$kind] : $this->bank->raw[$kind] = $raw;
    $said = '';
    try {
        $id === null ? ($this->start)() : app()->call([new CheckPaymentJob($id), 'handle']);
    } catch (Throwable $e) {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            $said .= $cause->getMessage().$cause->getTraceAsString();
        }
    }
    $all = $said.($this->stored)().implode("\n", $this->logged);
    expect($this->logged)->not->toBe([])->and($all)->not->toContain('store_passwd');
    foreach ($this->secrets as $secret) {
        expect(str_contains($all, $secret))->toBeFalse("found: {$secret}");
    }
})->with(['page', 'ask'])->with([
    'no answer' => [null], 'an error' => [[500, Bank::PASSWORD.' '.Bank::HOLDER]], 'no JSON' => [[200, '<p>'.Bank::PASSWORD]], 'sent on' => [[302, '']],
    'not let in' => [[200, '{"APIConnect":"FAILED","status":"FAILED","failedreason":"'.Bank::HOLDER.'"}']],
]);
