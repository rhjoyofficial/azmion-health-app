<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Models\User;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Enums\QueueStatus;
use App\Modules\Booking\Enums\RefundReason;

/** How an instant consult ends, decided by the caller of PatientLine::end() under its locks. */
final readonly class LineEnd
{
    /**
     * @param  string  $reason  a word of the code, for the history of the booking
     * @param  RefundShare|null  $owed  null: nothing goes back, or nothing was paid
     * @param  string|null  $notice  a key of BookingNotices for the patient's side; null: whoever ended it needs none
     */
    public function __construct(
        public BookingStatus $booking,
        public QueueStatus $entry,
        public string $reason,
        public ?RefundShare $owed = null,
        public ?User $by = null,
        public ?string $words = null,
        public ?string $refundTo = null,
        public ?string $notice = null,
    ) {}

    /** Nobody took the patient in time, or no shift runs any more: the share for that, stored when the consult was sold. */
    public static function nobodyCame(RuleSnapshot $rules): self
    {
        return new self(BookingStatus::Cancelled, QueueStatus::TimedOut, RefundReason::InstantQueueTimeout->value,
            new RefundShare($rules->queueTimeoutBp, RefundReason::InstantQueueTimeout), notice: BookingNotices::QUEUE_NOBODY);
    }

    /** The consult was held and has ended. WP-16 calls it at the end of the call. */
    public static function held(?User $by = null): self
    {
        return new self(BookingStatus::Completed, QueueStatus::Done, 'consult_ended', by: $by);
    }
}
