<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\TranId;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LogicException;

/**
 * SSLCommerz as its page describes it (https://developer.sslcommerz.com/doc/v4/, read on 28 Dec 2026), for tests. Nothing leaves the
 * house: every call is answered here, and a call to any other address or path ends the test. The names of the fields are those of the
 * page; the card, the name of its holder and the numbers are invented.
 */
final class SslCommerzFake
{
    public const string STORE = 'dorodi-test-store';

    /** With the signs that a careless address or text would break. */
    public const string PASSWORD = 'geheim&8Qz=%2B pass';

    public const string SANDBOX = 'https://sandbox.sslcommerz.com';

    public const string LIVE = 'https://securepay.sslcommerz.com';

    public const string CARD = '418117XXXXXX6675';

    public const string HOLDER = 'ABDUL KARIM TESTHOLDER';

    private const string ASK = '/validator/api/merchantTransIDvalidationAPI.php';

    /** @var array<string, mixed>|null the answer to a new page; null: the usual one */
    public ?array $page = null;

    /** @var array<string, list<array<string, mixed>>> our number => what the bank knows under it */
    public array $tries = [];

    /** @var array<string, array<string, mixed>> val_id => the answer to the question about it */
    public array $validations = [];

    /** @var array<string, mixed> */
    public array $refund = [];

    /** @var array<string, mixed> */
    public array $refundState = [];

    /** @var list<string> no answer at all, for these: page, ask, validation, refund, refund_state */
    public array $silent = [];

    /** @var array<string, array{0: int, 1: string, 2?: array<string, string>}> the same words => status, body and headers of a raw answer */
    public array $raw = [];

    /** @var list<array{kind: string, method: string, host: string, fields: array<string, string>, depth: int}> */
    public array $calls = [];

    /** Runs while the bank is asked. */
    public ?Closure $meanwhile = null;

    public static function boot(): self
    {
        config(['payments.gateway' => 'sslcommerz', 'payments.sslcommerz' => ['store_id' => self::STORE, 'store_password' => self::PASSWORD]]);
        $bank = new self;
        Http::preventStrayRequests();
        Http::fake($bank->answer(...));

        return $bank;
    }

    public function answer(Request $request): PromiseInterface
    {
        $url = parse_url($request->url());
        // From the line itself: what a sign in the password does to an address is seen here.
        parse_str($request->method() === 'GET' ? ($url['query'] ?? '') : $request->body(), $fields);
        $path = $url['path'] ?? '';
        $kind = match (true) {
            $path === '/gwprocess/v4/api.php' && $request->method() === 'POST' => 'page',
            $path === '/validator/api/validationserverAPI.php' && $request->method() === 'GET' => 'validation',
            $path === self::ASK && $request->method() === 'GET' && isset($fields['refund_ref_id']) => 'refund_state',
            $path === self::ASK && $request->method() === 'GET' && isset($fields['bank_tran_id']) => 'refund',
            $path === self::ASK && $request->method() === 'GET' && isset($fields['tran_id']) => 'ask',
            default => throw new LogicException('a call the page does not know: '.$request->method().' '.$path),
        };
        $this->calls[] = ['kind' => $kind, 'method' => $request->method(), 'host' => ($url['scheme'] ?? '').'://'.($url['host'] ?? ''), 'fields' => $fields, 'depth' => DB::transactionLevel()];
        if ($this->meanwhile !== null) {
            ($this->meanwhile)($kind);
        }
        if (in_array($kind, $this->silent, true)) {
            // As the client says it: with the whole address, and the password stands in it.
            throw new ConnectionException('cURL error 28: Operation timed out after 15001 milliseconds for '.$request->url());
        }
        if (isset($this->raw[$kind])) {
            return Http::response($this->raw[$kind][1], $this->raw[$kind][0], $this->raw[$kind][2] ?? []);
        }

        return Http::response(json_encode(match ($kind) {
            'page' => $this->page ?? self::session(),
            'validation' => $this->validations[$fields['val_id']] ?? ['status' => 'INVALID_TRANSACTION', 'APIConnect' => 'DONE'],
            'ask' => self::found($this->tries[$fields['tran_id']] ?? []),
            'refund' => $this->refund,
            'refund_state' => $this->refundState,
        }, JSON_THROW_ON_ERROR));
    }

    /** @return list<string> */
    public function kinds(): array
    {
        return array_column($this->calls, 'kind');
    }

    /** @return array<string, mixed> the answer that opens a page, shortened to what the page of SSLCommerz explains */
    public static function session(string $host = self::SANDBOX): array
    {
        return ['status' => 'SUCCESS', 'failedreason' => '', 'sessionkey' => 'F298BC45B0688E02768900C4F6B28C8B', 'gw' => ['visa' => 'visacard'],
            'redirectGatewayURL' => $host.'/gwprocess/v4/bankgw/indexhtml.php?mamount=500.00', 'GatewayPageURL' => $host.'/gwprocess/v4/gw.php?Q=PAY&SESSIONKEY=F298BC45B0688E02768900C4F6B28C8B',
            'storeBanner' => '', 'storeLogo' => '', 'desc' => []];
    }

    /**
     * @param  list<array<string, mixed>>  $tries
     * @return array<string, mixed>
     */
    public static function found(array $tries): array
    {
        return ['APIConnect' => 'DONE', 'no_of_trans_found' => count($tries), 'element' => $tries];
    }

    /**
     * One try that was paid, with everything the page lists, the card and its holder included.
     *
     * @param  array<string, mixed>  $but
     * @return array<string, mixed>
     */
    public static function paid(string $tranId, array $but = []): array
    {
        return array_filter([...[
            'val_id' => '2701151205001VaLiD0000000000', 'status' => 'VALID', 'validated_on' => '2027-01-15 12:05:10', 'currency_type' => 'BDT', 'currency_amount' => '500.00',
            'currency_rate' => '1.0000', 'base_fair' => '0.00', 'value_a' => '', 'value_b' => '', 'value_c' => '', 'value_d' => '', 'tran_date' => '2027-01-15 12:05:00',
            'tran_id' => $tranId, 'amount' => '500.00', 'store_amount' => '487.5', 'bank_tran_id' => '2701151205001BaNk0000000000', 'card_type' => 'VISA-Brac bank',
            'risk_title' => 'Safe', 'risk_level' => '0', 'currency' => 'BDT', 'card_no' => self::CARD, 'card_issuer' => 'TRUST BANK, LTD.', 'card_brand' => 'VISA',
            'card_issuer_country' => 'Bangladesh', 'card_issuer_country_code' => 'BD', 'card_holder' => self::HOLDER, 'emi_instalment' => '0', 'emi_amount' => '0.00', 'error' => '',
        ], ...$but], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * One try that was not paid.
     *
     * @param  array<string, mixed>  $but
     * @return array<string, mixed>
     */
    public static function notPaid(string $tranId, string $status = 'FAILED', array $but = []): array
    {
        return self::paid($tranId, ['val_id' => '', 'status' => $status, 'bank_tran_id' => '2701151202001NoPe0000000000', 'tran_date' => '2027-01-15 12:02:00', 'error' => 'Declined', ...$but]);
    }

    /**
     * A notice as the bank sends it, signed as its own library checks it (SslCommerzNotification::SSLCOMMERZ_hash_verify).
     *
     * @param  array<string, mixed>  $but
     * @return array<string, mixed>
     */
    public static function notice(string $tranId, array $but = [], string $password = self::PASSWORD): array
    {
        $body = [...array_diff_key(self::paid($tranId), array_flip(['validated_on', 'card_holder', 'emi_instalment', 'emi_amount', 'error'])), 'store_id' => self::STORE, ...$but];
        $keys = array_keys($body);
        sort($keys);
        $signed = [...$body, 'store_passwd' => md5($password)];
        ksort($signed);
        $text = implode('&', array_map(static fn (string $key, mixed $value): string => "{$key}={$value}", array_keys($signed), $signed));

        return [...$body, 'verify_sign' => md5($text), 'verify_key' => implode(',', $keys), 'cus_fax' => '01711111111', 'cus_name' => self::HOLDER];
    }

    /**
     * A payment of this company, as StartPayment leaves it, without a booking behind it.
     *
     * @param  array<string, mixed>  $but
     */
    public static function payment(array $but = []): Payment
    {
        return Payment::factory()->create(['tran_id' => TranId::next('P'), 'status' => 'pending', ...$but]);
    }
}
