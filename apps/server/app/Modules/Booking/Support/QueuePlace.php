<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\QueueEntry;

/** The answer of ReadQueue. */
final readonly class QueuePlace
{
    /** Not in the line yet: the payment comes first. */
    public const string UNPAID = 'unpaid';

    public const string WAITING = 'waiting';

    public const string ASSIGNED = 'assigned';

    public const string ENDED = 'ended';

    /**
     * @param  self::*  $word
     * @param  int|null  $ahead  how many stand before; while waiting
     * @param  int|null  $waitMinutes  while waiting; null when no doctor is there who could take this patient
     */
    public function __construct(public Booking $booking, public ?QueueEntry $entry, public string $word, public ?int $ahead = null, public ?int $waitMinutes = null) {}
}
