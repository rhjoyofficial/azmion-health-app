<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

/** One medicine of a signed paper as a pharmacy may read it: what it is and how it is taken, and never a word of the doctor beside it. */
final readonly class PharmacyLine
{
    /**
     * @param  string  $name  with its strength, as printed
     * @param  string  $contents  what is in it, as printed
     * @param  int|null  $pieces  tablets or capsules for the whole course; null: they cannot be counted
     */
    public function __construct(
        public string $itemId,
        public ?string $medicineId,
        public string $name,
        public string $contents,
        public string $sentenceBn,
        public string $sentenceEn,
        public ?int $pieces,
    ) {}
}
