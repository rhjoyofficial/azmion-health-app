<?php

declare(strict_types=1);

namespace App\Core\Directory;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * The filters of the public doctor list (PublicDoctorDirectory::list). All are optional; null means "not asked".
 * Every value arrives validated by the caller (the website's DoctorSearchRequest): this object only carries them.
 *
 *   new DoctorFilters(speciality: 'cardiology', feeMaxTaka: 800)
 */
final readonly class DoctorFilters
{
    /** The start of a Dhaka day as a UTC moment: only doctors with a free time on or after that day. */
    public ?CarbonImmutable $availableFrom;

    /**
     * @param  string|null  $q  plain text for the name search, matched as a literal
     * @param  string|null  $speciality  a speciality slug; matches any speciality of the doctor
     * @param  string|null  $language  a language code from DirectoryOptions::$languages
     * @param  string|null  $sex  a value from DirectoryOptions::$sexes
     * @param  int|null  $feeMinTaka  whole taka, held against DoctorCard::$feeFromTaka
     * @param  int|null  $feeMaxTaka  whole taka, held against DoctorCard::$feeFromTaka
     */
    public function __construct(
        public ?string $q = null,
        public ?string $speciality = null,
        public ?string $language = null,
        public ?string $sex = null,
        public ?int $feeMinTaka = null,
        public ?int $feeMaxTaka = null,
        ?CarbonInterface $availableFrom = null,
    ) {
        if (($feeMinTaka !== null && $feeMinTaka < 0) || ($feeMaxTaka !== null && $feeMaxTaka < 0)) {
            throw new InvalidArgumentException('DoctorFilters: a fee is whole taka, 0 or more.');
        }
        if ($feeMinTaka !== null && $feeMaxTaka !== null && $feeMinTaka > $feeMaxTaka) {
            throw new InvalidArgumentException('DoctorFilters: feeMinTaka cannot be above feeMaxTaka.');
        }
        $this->availableFrom = $availableFrom === null ? null : CarbonImmutable::instance($availableFrom)->utc();
    }

    /** True when nothing is asked: the list is the whole directory in its default order. */
    public function isEmpty(): bool
    {
        return $this->q === null && $this->speciality === null && $this->language === null && $this->sex === null
            && $this->feeMinTaka === null && $this->feeMaxTaka === null && $this->availableFrom === null;
    }
}
