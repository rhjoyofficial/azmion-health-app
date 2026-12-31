<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/** What a patient asks for at the price step. The steps come by themselves. */
final readonly class DiscountWish
{
    /** "Use my tokens": as many as may be used. Above every price. */
    public const int ALL = 10_000_000;

    /**
     * @param  string|null  $code  as it was typed
     * @param  int  $tokenTaka  pay at most this much with tokens; less is taken when fewer may be used
     */
    public function __construct(public ?string $code = null, public int $tokenTaka = 0) {}
}
