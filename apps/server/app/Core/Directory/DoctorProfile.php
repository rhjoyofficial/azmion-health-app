<?php

declare(strict_types=1);

namespace App\Core\Directory;

use InvalidArgumentException;

/**
 * The public profile of one doctor (PublicDoctorDirectory::find; FR-DOC-07): the card, plus the short bio, the
 * qualifications and the fee rows. Nothing else of a doctor is public: no contact phone, no credential fact beyond
 * the BMDC number on the card, no status history, nothing about a document.
 */
final readonly class DoctorProfile
{
    /**
     * @param  string|null  $bio  in the language asked, else the other language, else null
     * @param  list<array{degree: string, institute: string|null, year: int|null}>  $qualifications  in the doctor's own order
     * @param  list<DoctorFee>  $fees
     */
    public function __construct(
        public DoctorCard $card,
        public ?string $bio,
        public array $qualifications,
        public array $fees,
    ) {
        foreach ($qualifications as $qualification) {
            if (array_keys($qualification) !== ['degree', 'institute', 'year']) {
                throw new InvalidArgumentException('DoctorProfile: a qualification is exactly degree, institute, year.');
            }
        }
        /** @var mixed $fee the types above are a promise of the caller; PHP itself does not hold a list to them */
        foreach ($fees as $fee) {
            if (! $fee instanceof DoctorFee) {
                throw new InvalidArgumentException('DoctorProfile: fees are DoctorFee rows.');
            }
        }
    }

    /**
     * The profile as page props: the card's fields, plus bio, qualifications and fees.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            ...$this->card->toArray(),
            'bio' => $this->bio,
            'qualifications' => $this->qualifications,
            'fees' => array_map(fn (DoctorFee $fee): array => $fee->toArray(), $this->fees),
        ];
    }
}
