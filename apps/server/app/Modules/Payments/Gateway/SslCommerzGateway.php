<?php

declare(strict_types=1);

namespace App\Modules\Payments\Gateway;

use App\Core\Http\PublicUrl;
use App\Modules\Payments\Contracts\BankPage;
use App\Modules\Payments\Contracts\BankRefund;
use App\Modules\Payments\Contracts\BankState;
use App\Modules\Payments\Contracts\BankTry;
use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Contracts\PaymentGateway;
use App\Modules\Payments\Contracts\PaymentOrder;
use App\Modules\Payments\Contracts\RefundOrder;
use Closure;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use JsonException;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Throwable;

/**
 * SSLCommerz v4, as its page describes it on 28 Dec 2026 (https://developer.sslcommerz.com/doc/v4/). Made by SslCommerzAccount only.
 *
 * Its password goes out with every call, and in a question it stands in the address. So nothing of a call ever leaves this class: an
 * error is a word of ours, without the error behind it, and nothing the bank sent is repeated.
 */
final class SslCommerzGateway implements PaymentGateway
{
    /** A word of its own: finance must look into the panel of the bank (SendRefund). */
    public const string REFUND_CANCELLED = 'refund_cancelled';

    private const string PAGE = '/gwprocess/v4/api.php';

    private const string VALIDATION = '/validator/api/validationserverAPI.php';

    /** One address for three questions; the fields say which: a payment, a refund to make, a refund that was made. */
    private const string PAYMENTS = '/validator/api/merchantTransIDvalidationAPI.php';

    private const int ANSWER_BYTES_MAX = 1_048_576;

    /** What was bought is a health matter: the bank reads the same two words for every payment. */
    private const string SOLD = 'Health service';

    public function __construct(
        private readonly SslCommerzHost $host,
        private readonly string $storeId,
        #[SensitiveParameter] private readonly string $password,
        private readonly Factory $http,
        private readonly LoggerInterface $log,
    ) {}

    public function name(): string
    {
        return GatewayBinding::SSLCOMMERZ;
    }

    public function minimumTaka(): int
    {
        return GatewayBinding::MINIMUM_TAKA;
    }

    public function clearingAccount(): string
    {
        return GatewayBinding::CLEARING;
    }

    /** Whoever starts a payment passes over the error (the row waits for the check plan), so it is written down here. */
    public function open(PaymentOrder $order): BankPage
    {
        try {
            return $this->page($order);
        } catch (GatewayFailed $e) {
            $this->log->warning('payments.no_page', ['payment_id' => $order->paymentId, 'reason' => $e->why]);
            throw $e;
        }
    }

    public function ask(string $tranId, ?string $valId = null): array
    {
        $validated = null;
        $noValidation = null;
        if ($valId !== null) {
            try {
                $validated = SslCommerzAnswer::validation($this->get(self::VALIDATION, ['val_id' => $valId]), $tranId);
            } catch (GatewayFailed $e) {
                $noValidation = $e;
            }
        }
        try {
            $tries = SslCommerzAnswer::tries($this->get(self::PAYMENTS, ['tran_id' => $tranId]), $tranId);
        } catch (GatewayFailed $e) {
            // The bank said "paid" to the first question: that stands, whatever became of the second.
            return $validated !== null ? [$validated] : throw $e;
        }
        if ($validated !== null) {
            return SslCommerzAnswer::with($validated, $tries);
        }
        if ($noValidation !== null && ! array_any($tries, static fn (BankTry $try): bool => $try->state === BankState::Valid)) {
            throw $noValidation;
        }

        return $tries;
    }

    /** "success" only says that the bank took the request. Whether the money is back is asked later, with refundState(). */
    public function refund(RefundOrder $order): BankRefund
    {
        $answer = $this->get(self::PAYMENTS, ['bank_tran_id' => $order->bankTranId, 'refund_trans_id' => $order->refundNo,
            'refund_amount' => self::sum($order->amountTaka), 'refund_remarks' => 'Refund']);
        SslCommerzAnswer::letIn($answer);
        if (isset($answer['bank_tran_id']) && SslCommerzAnswer::number($answer, 'bank_tran_id') !== $order->bankTranId) {
            throw new GatewayFailed('a refund of another payment');
        }

        return match ($answer['status'] ?? null) {
            'success', 'processing' => new BankRefund('processing', SslCommerzAnswer::number($answer, 'refund_ref_id') ?? throw new GatewayFailed('a refund without a number of the bank')),
            'failed' => new BankRefund('refused'),
            default => throw new GatewayFailed('a refund with a new word'),
        };
    }

    public function refundState(RefundOrder $order): BankRefund
    {
        $ref = $order->bankRef ?? throw new GatewayFailed('no number of the bank to ask with');
        $answer = $this->get(self::PAYMENTS, ['refund_ref_id' => $ref]);
        SslCommerzAnswer::letIn($answer);
        if (SslCommerzAnswer::number($answer, 'refund_ref_id') !== $ref) {
            throw new GatewayFailed('a refund of another payment');
        }

        return match ($answer['status'] ?? null) {
            'refunded' => new BankRefund('done', $ref),
            'processing' => new BankRefund('processing', $ref),
            // The bank's page explains it with the sentence of "refunded". Called refused, the money could go back twice.
            'cancelled' => throw new GatewayFailed(self::REFUND_CANCELLED),
            default => throw new GatewayFailed('a refund with a new word'),
        };
    }

    /** Every field that leaves the house (decision 50): the name and phone of the payer, and nothing about whom or what it is for. */
    private function page(PaymentOrder $order): BankPage
    {
        $phone = $order->payerPhone ?? throw new GatewayFailed('no phone of the payer');
        $name = Str::squish((string) preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]+/u', ' ', $order->payerName));
        $fields = [
            'total_amount' => self::sum($order->amountTaka),
            'currency' => 'BDT',
            'tran_id' => $order->tranId,
            'success_url' => PublicUrl::to('/payments/sslcommerz/return/success'),
            'fail_url' => PublicUrl::to('/payments/sslcommerz/return/fail'),
            'cancel_url' => PublicUrl::to('/payments/sslcommerz/return/cancel'),
            'ipn_url' => PublicUrl::to('/webhooks/sslcommerz/ipn'),
            'emi_option' => '0',
            'cus_name' => $name === '' ? 'Customer' : mb_substr($name, 0, 50),
            // The bank wants a mail and an address of the payer. It gets our mail and the city of our office.
            'cus_email' => (string) config('mail.from.address'),
            'cus_add1' => 'Dhaka',
            'cus_city' => 'Dhaka',
            'cus_postcode' => '1000',
            'cus_country' => 'Bangladesh',
            'cus_phone' => mb_substr($phone, 0, 20),
            'shipping_method' => 'NO',
            'num_of_item' => '1',
            'product_name' => self::SOLD,
            'product_category' => self::SOLD,
            'product_profile' => 'non-physical-goods',
            ...$this->store(),
        ];
        $answer = $this->read(fn (PendingRequest $line): Response => $line->asForm()->post($this->host->value.self::PAGE, $fields));
        if (($answer['status'] ?? null) !== 'SUCCESS') {
            throw new GatewayFailed('the page was refused');
        }
        $session = $answer['sessionkey'] ?? null;
        if (! is_string($session) || preg_match('/\A[A-Za-z0-9_-]{1,50}\z/D', $session) !== 1) {
            throw new GatewayFailed('a page without a session');
        }
        $address = $answer['GatewayPageURL'] ?? null;
        if (! is_string($address) || ! $this->host->owns($address)) {
            throw new GatewayFailed('a page that is not its own');
        }

        return new BankPage($session, $address);
    }

    /**
     * @param  array<string, string>  $fields
     * @return array<array-key, mixed>
     */
    private function get(string $path, array $fields): array
    {
        return $this->read(fn (PendingRequest $line): Response => $line->get($this->host->value.$path, [...$fields, 'format' => 'json', ...$this->store()]));
    }

    /**
     * @param  Closure(PendingRequest): Response  $call
     * @return array<array-key, mixed>
     */
    private function read(Closure $call): array
    {
        try {
            $response = $call($this->line());
            $status = $response->status();
            $body = $response->body();
        } catch (Throwable) {
            // Its text holds the whole address, and the password with it: it ends here.
            throw new GatewayFailed('no answer');
        }
        if ($status !== 200) {
            throw new GatewayFailed("an answer {$status}");
        }
        if (strlen($body) > self::ANSWER_BYTES_MAX) {
            throw new GatewayFailed('an answer that is too long');
        }
        try {
            $answer = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $answer = null;
        }

        return is_array($answer) ? $answer : throw new GatewayFailed('an answer that is no JSON');
    }

    private function line(): PendingRequest
    {
        return $this->http->connectTimeout(5)->timeout(15)->withoutRedirecting()
            ->withOptions(['verify' => true, 'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT]);
    }

    /** @return array{store_id: string, store_passwd: string} */
    private function store(): array
    {
        return ['store_id' => $this->storeId, 'store_passwd' => $this->password];
    }

    private static function sum(int $taka): string
    {
        return "{$taka}.00";
    }
}
