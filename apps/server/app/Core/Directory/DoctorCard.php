<?php

declare(strict_types=1);

namespace App\Core\Directory;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * One public doctor as a list shows it (PublicDoctorDirectory). The kit card `kit/display/doctor-card.tsx` takes
 * exactly what toArray() gives (its type DoctorCardData): every field but `sex`. Texts are in the language asked.
 */
final readonly class DoctorCard
{
    /** The next free time as a UTC moment; null when the doctor has no free time listed (never an invented time). */
    public ?CarbonImmutable $nextFreeAt;

    /**
     * @param  string  $id  the doctor's public id (the one the profile address is built from)
     * @param  string  $name  the name without the title
     * @param  string|null  $title  "Dr.", "Prof. Dr." ...; kept apart from the name
     * @param  string|null  $photoUrl  a same-origin path, or null
     * @param  string|null  $photoSmallUrl  a same-origin path of the small copy, or null
     * @param  list<string>  $specialities  names in the language asked, the primary one first
     * @param  string|null  $qualificationLine  the degrees on one line ("MBBS, FCPS (Medicine)")
     * @param  string  $bmdcNumber  as registered; a sample doctor's reads `SAMPLE-...`
     * @param  list<string>  $languages  language codes (`bn`, `en`, ...)
     * @param  string  $sex  `female`, `male` or `other`; for the filter only, never sent to a page
     * @param  int|null  $feeFromTaka  the lowest scheduled fee in whole taka, or null
     * @param  bool  $isSample  true for a sample doctor: every screen shows the "Sample" tag
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $title,
        public ?string $photoUrl,
        public ?string $photoSmallUrl,
        public array $specialities,
        public ?string $qualificationLine,
        public string $bmdcNumber,
        public array $languages,
        public string $sex,
        public ?int $feeFromTaka,
        ?CarbonInterface $nextFreeAt,
        public bool $isSample,
    ) {
        foreach ([$photoUrl, $photoSmallUrl] as $path) {
            // A path of this server only: never another host, a scheme or a protocol-relative address.
            if ($path !== null && preg_match('~^/(?![/\\\\])[^\s\\\\]*$~D', $path) !== 1) {
                throw new InvalidArgumentException('DoctorCard: a photo address is a same-origin path (it starts with one "/"), or null.');
            }
        }
        if ($feeFromTaka !== null && $feeFromTaka < 0) {
            throw new InvalidArgumentException('DoctorCard: feeFromTaka is whole taka, 0 or more, or null.');
        }
        $this->nextFreeAt = $nextFreeAt === null ? null : CarbonImmutable::instance($nextFreeAt)->utc();
    }

    /**
     * The card as page props, with the field names of this class (the kit's DoctorCardData). The time is an
     * ISO 8601 UTC string; the kit shows it in Dhaka time. The sex stays behind: no page shows it.
     *
     * @return array{id: string, name: string, title: string|null, photoUrl: string|null, photoSmallUrl: string|null,
     *     specialities: list<string>, qualificationLine: string|null, bmdcNumber: string, languages: list<string>,
     *     feeFromTaka: int|null, nextFreeAt: string|null, isSample: bool}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'title' => $this->title,
            'photoUrl' => $this->photoUrl,
            'photoSmallUrl' => $this->photoSmallUrl,
            'specialities' => $this->specialities,
            'qualificationLine' => $this->qualificationLine,
            'bmdcNumber' => $this->bmdcNumber,
            'languages' => $this->languages,
            'feeFromTaka' => $this->feeFromTaka,
            'nextFreeAt' => $this->nextFreeAt?->format('Y-m-d\TH:i:s\Z'),
            'isSample' => $this->isSample,
        ];
    }
}
