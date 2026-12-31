<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

/** What a pharmacy says to one medicine: it does not have it, or it has it for this price. */
final readonly class OfferLine
{
    /**
     * @param  int|null  $pieces  tablets or capsules; null for what cannot be counted
     * @param  int  $taka  for the whole line
     */
    public function __construct(public bool $has, public ?int $pieces = null, public int $taka = 0) {}
}
