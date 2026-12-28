<?php

declare(strict_types=1);

namespace App\Modules\Payments\Enums;

/** checkouts.status */
enum CheckoutStatus: string
{
    /** No attempt is open: nothing is put aside. */
    case Open = 'open';

    /** Exactly one attempt is open; it holds the wallet part and the dues of the basket. */
    case AwaitingPayment = 'awaiting_payment';

    case Paid = 'paid';
    case Free = 'free';
    case Expired = 'expired';
    case Cancelled = 'cancelled';
    case Refunded = 'refunded';
    case PartiallyRefunded = 'partially_refunded';

    /** Bought, whatever went back since. */
    public const array BOUGHT = ['paid', 'free', 'partially_refunded', 'refunded'];

    /** Not bought and not over. */
    public const array LIVING = ['open', 'awaiting_payment'];
}
