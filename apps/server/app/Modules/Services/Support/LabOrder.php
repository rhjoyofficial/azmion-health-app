<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

/** What a patient ordered on the page of the labs, checked for its shape and nothing more. */
final readonly class LabOrder
{
    public const string HOME = 'lab_home_collection';

    public const string WALK_IN = 'lab_walk_in';

    /**
     * @param  self::HOME|self::WALK_IN  $kind
     * @param  list<string>  $serviceIds  rows of the price list of this lab
     * @param  int  $shownTaka  the sum the page showed; another sum orders nothing
     * @param  string|null  $upazilaId  where somebody comes to; null for a visit at the lab
     * @param  string|null  $day  of the visit, in Dhaka
     * @param  string|null  $window  a part of that day (VisitTimes)
     * @param  string|null  $formId  of the page it was sent from: a second tap finds the order of the first
     */
    public function __construct(
        public string $kind,
        public string $partnerId,
        public array $serviceIds,
        public int $shownTaka,
        public ?string $upazilaId = null,
        public ?string $address = null,
        public ?string $day = null,
        public ?string $window = null,
        public ?string $formId = null,
    ) {}

    public function isHome(): bool
    {
        return $this->kind === self::HOME;
    }
}
