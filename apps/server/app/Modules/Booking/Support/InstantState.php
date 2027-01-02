<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use Carbon\CarbonImmutable;

/** The answer of InstantDesk. Only `open` can be bought. */
final readonly class InstantState
{
    public const string OPEN = 'open';

    public const string BUSY = 'busy';

    public const string NO_DOCTOR = 'no_doctor';

    public const string CLOSED = 'closed';

    /**
     * @param  self::*  $word
     * @param  int|null  $waitMinutes  with `open` and `busy`
     * @param  CarbonImmutable|null  $opensAt  with `closed`: the start of the next published shift, if there is one
     */
    public function __construct(public string $word, public ?int $waitMinutes = null, public ?CarbonImmutable $opensAt = null) {}

    public function isOpen(): bool
    {
        return $this->word === self::OPEN;
    }
}
