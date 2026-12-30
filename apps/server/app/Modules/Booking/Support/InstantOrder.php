<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

/** What somebody sends to stand in the line of "a doctor now": the way to talk, the price the page showed, and the danger check. */
final readonly class InstantOrder
{
    /**
     * @param  'video'|'audio'  $mode
     * @param  bool  $isUrgent  the check is one with a ticked sign, and the person still wants a doctor of ours. Only a stored check makes
     *                          it true: what the browser says alone moves nobody to the front
     */
    public function __construct(public string $mode, public int $feeShownTaka, public ?string $dangerCheckId, public bool $isUrgent = false) {}
}
