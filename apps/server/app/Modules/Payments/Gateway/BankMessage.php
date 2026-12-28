<?php

declare(strict_types=1);

namespace App\Modules\Payments\Gateway;

use App\Modules\Payments\Models\Payment;
use Illuminate\Http\Request;

/** What somebody sent to one of the two open addresses of the bank (plan-WP-13 decisions 10 and 11): read as it came, small, and tied to a payment of SSLCommerz or to none. */
final readonly class BankMessage
{
    /** TranId: a letter and 29 more. */
    public const string OUR_NUMBER = '/\A[A-Za-z0-9-]{1,30}\z/D';

    private const int BYTES_MAX = 16_384;

    private const int FIELDS_MAX = 100;

    /** @param array<array-key, mixed> $body */
    private function __construct(public array $body) {}

    /** Null: too big to be a message of the bank. The body itself, not the input of the framework: that one is trimmed, and a signature would break. */
    public static function from(Request $request): ?self
    {
        $text = $request->isMethod('POST') ? $request->getContent() : ($request->getQueryString() ?? '');
        if (strlen($text) > self::BYTES_MAX || substr_count($text, '&') >= self::FIELDS_MAX) {
            return null;
        }
        parse_str($text, $body);

        return new self($body);
    }

    public function payment(): ?Payment
    {
        $tranId = $this->body['tran_id'] ?? null;

        return is_string($tranId) && preg_match(self::OUR_NUMBER, $tranId) === 1
            ? Payment::query()->where('gateway', GatewayBinding::SSLCOMMERZ)->where('tran_id', $tranId)->first() : null;
    }
}
