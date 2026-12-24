<?php

declare(strict_types=1);

namespace App\Core\Directory;

use Carbon\CarbonImmutable;

/** The doctor of a health video as the pages name them (VideoDoctors::named()). Every value is public on the doctor's own page too. */
final readonly class VideoDoctor
{
    /**
     * @param  string|null  $title  "Dr.", "Prof. Dr." ...; kept apart from the name
     * @param  string|null  $photoSmallUrl  a same-origin path of the small photo, or null
     * @param  CarbonImmutable|null  $registeredUntil  the last day of the BMDC registration as written, or null
     * @param  bool  $isListed  may be booked now; false = the videos of this doctor are not shown at this moment
     */
    public function __construct(
        public string $id,
        public ?string $title,
        public string $name,
        public string $bmdcNumber,
        public ?string $photoSmallUrl,
        public ?CarbonImmutable $registeredUntil,
        public bool $isListed,
    ) {}
}
