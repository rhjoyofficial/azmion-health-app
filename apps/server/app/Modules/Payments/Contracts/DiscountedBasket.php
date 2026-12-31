<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/** The basket as the module of the perks needs to see it: whose it is, what it buys, from whom. */
final readonly class DiscountedBasket
{
    /**
     * @param  string|null  $id  null: it is not written yet
     * @param  int  $listTaka  the price before any discount, without dues
     * @param  string|null  $doctorId  null: nobody knows yet who it will be
     */
    public function __construct(
        public ?string $id,
        public string $payerId,
        public string $personId,
        public string $purposeType,
        public int $listTaka,
        public ?string $doctorId,
    ) {}
}
