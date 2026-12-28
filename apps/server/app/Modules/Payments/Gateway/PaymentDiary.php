<?php

declare(strict_types=1);

namespace App\Modules\Payments\Gateway;

use App\Core\Time\Clock;
use App\Modules\Payments\Contracts\BankTry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentEvent;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Support\Facades\DB;

/**
 * The diary of what a bank said about a payment, `payment_events` (plan-WP-13 decision 11, threats T18 and T19). Rows are only added and
 * never go away, so little gets in: the fields below, each only in its own shape, and sealed. No card, no holder, no bank of the card.
 */
final class PaymentDiary
{
    public const string NOTICE = 'ipn';

    public const string BROWSER = 'return_url';

    private const string LIST = 'status_query';

    private const string VALIDATION = 'validation';

    /** Whoever calls again and again fills no table. What is not written down is asked all the same. */
    private const int ROWS_MAX = 50;

    private const string SUM = '/\A[0-9]{1,12}(\.[0-9]{1,2})?\z/D';

    private const string CURRENCY = '/\A[A-Z]{3}\z/D';

    private const array NOTICE_FIELDS = [
        'status' => '/\A(VALID|VALIDATED|FAILED|CANCELLED|EXPIRED|UNATTEMPTED|PENDING)\z/D',
        'tran_id' => BankMessage::OUR_NUMBER,
        'val_id' => '/\A[A-Za-z0-9._-]{1,80}\z/D',
        'bank_tran_id' => '/\A[A-Za-z0-9._-]{1,80}\z/D',
        'amount' => self::SUM,
        'store_amount' => self::SUM,
        'currency' => self::CURRENCY,
        'currency_type' => self::CURRENCY,
        'currency_amount' => self::SUM,
        'risk_level' => '/\A[0-9]\z/D',
        'card_brand' => '/\A(VISA|MASTER|AMEX|IB|MOBILE BANKING)\z/D',
        'tran_date' => '/\A[0-9]{4}(-[0-9]{2}){2} [0-9]{2}(:[0-9]{2}){2}\z/D',
    ];

    private const array FROM_ANYBODY = ['status', 'tran_id'];

    public function __construct(private readonly StringEncrypter $seal, private readonly Clock $clock) {}

    /**
     * A notice. Without a right signature anybody may have sent it, so only which payment and which state it names is kept.
     *
     * @param  array<array-key, mixed>  $body
     */
    public function notice(Payment $payment, array $body, bool $isSigned): void
    {
        $kept = [];
        foreach (self::NOTICE_FIELDS as $field => $shape) {
            $value = $body[$field] ?? null;
            if (is_string($value) && preg_match($shape, $value) === 1 && ($isSigned || in_array($field, self::FROM_ANYBODY, true))) {
                $kept[$field] = $value;
            }
        }
        $this->fromOutside($payment, self::NOTICE, $kept, $isSigned);
    }

    /** A browser came back. It proves nothing; it helps whoever answers a question of the payer. */
    public function browser(Payment $payment, string $result): void
    {
        $this->fromOutside($payment, self::BROWSER, ['result' => $result], null);
    }

    /**
     * What the bank answered to our own question, written before it is acted on. The same news as last time is no news.
     *
     * @param  list<BankTry>  $tries
     */
    public function answer(Payment $payment, array $tries, bool $withValidation): void
    {
        $news = ['tries' => array_map(static fn (BankTry $try): array => [
            'state' => $try->state->value, 'number' => $try->bankTranId, 'validation' => $try->valId, 'paisa' => $try->paisa, 'currency' => $try->currency,
            'risky' => $try->isRisky, 'brand' => $try->cardBrand, 'at' => $try->at?->toIso8601ZuluString(),
        ], $tries)];
        $last = PaymentEvent::query()->where('payment_id', $payment->id)->whereIn('source', [self::LIST, self::VALIDATION])
            ->orderByDesc('received_at')->orderByDesc('id')->first();
        if ($tries !== [] && ($last === null || $this->read($last) !== $news)) {
            $this->write($payment, $withValidation ? self::VALIDATION : self::LIST, $news, null);
        }
    }

    /** The id of a validation from the last signed notice that says "paid". It is only asked about, never trusted. */
    public function validationId(Payment $payment): ?string
    {
        $notices = PaymentEvent::query()->where('payment_id', $payment->id)->where('source', self::NOTICE)->where('signature_ok', true)
            ->orderByDesc('received_at')->orderByDesc('id')->limit(self::ROWS_MAX)->get();
        foreach ($notices as $notice) {
            $said = $this->read($notice);
            if (in_array($said['status'] ?? null, ['VALID', 'VALIDATED'], true) && isset($said['val_id'])) {
                return $said['val_id'];
            }
        }

        return null;
    }

    /** @return array<string, mixed> what stands in a row; nothing when it cannot be opened (an old key) */
    public function read(PaymentEvent $row): array
    {
        try {
            $said = json_decode($this->seal->decryptString((string) ($row->payload['sealed'] ?? '')), true);
        } catch (DecryptException) {
            return [];
        }

        return is_array($said) ? $said : [];
    }

    /** @param array<string, mixed> $said */
    private function fromOutside(Payment $payment, string $source, array $said, ?bool $isSigned): void
    {
        $rows = DB::table('payment_events')->select('id')->where('payment_id', $payment->id)->where('source', $source)
            ->when($isSigned !== null, static fn ($query) => $query->where('signature_ok', $isSigned))->limit(self::ROWS_MAX);
        if (DB::query()->fromSub($rows, 'rows')->count() < self::ROWS_MAX) {
            $this->write($payment, $source, $said, $isSigned);
        }
    }

    /** @param array<string, mixed> $said */
    private function write(Payment $payment, string $source, array $said, ?bool $isSigned): void
    {
        PaymentEvent::query()->create(['payment_id' => $payment->id, 'source' => $source, 'signature_ok' => $isSigned, 'received_at' => $this->clock->now(),
            'payload' => ['sealed' => $this->seal->encryptString(json_encode($said, JSON_THROW_ON_ERROR))]]);
    }
}
