<?php

declare(strict_types=1);

namespace App\Modules\Payments\Enums;

/** payments.status */
enum PaymentStatus: string
{
    /** Our row stands, the company has not given a page yet. */
    case Initiated = 'initiated';

    case Pending = 'pending';

    /** The money came and something about it is not right: a person decides. */
    case OnHold = 'on_hold';

    /** Of a held payment nothing is left in whole taka. The end. */
    case Closed = 'closed';

    case Paid = 'paid';

    /** The three below may still become paid: one number may have several tries. */
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case Expired = 'expired';

    case Refunded = 'refunded';
    case PartiallyRefunded = 'partially_refunded';

    /** The attempt runs. At most one per basket. */
    public const array ATTEMPT = ['initiated', 'pending'];

    /** The money counts, whatever went back of it later. */
    public const array PAID = ['paid', 'partially_refunded', 'refunded'];

    /** Money is recorded on it. */
    public const array HAS_MONEY = ['on_hold', 'closed', 'paid', 'partially_refunded', 'refunded'];
}
