<?php

declare(strict_types=1);

namespace App\Modules\Payments\Enums;

/** refunds.status. Every row is born `requested` and walks (refunds_status_guard). */
enum RefundStatus: string
{
    /** Waits for a second person. Nothing is booked yet. */
    case Requested = 'requested';

    /** Decided and booked; the part for the bank waits to be sent. */
    case Approved = 'approved';

    /** Its number is stored, the bank was or is being asked. */
    case Initiated = 'initiated';

    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Rejected = 'rejected';

    /** It gives money back, or may still. */
    public const array LIVE = ['requested', 'approved', 'initiated', 'succeeded'];
}
