<?php

declare(strict_types=1);

namespace App\Core\Directory;

use InvalidArgumentException;

/**
 * One fee row of a public doctor profile, as the fee schedule holds it: for which speciality, which kind of
 * consult, which mode, and the fee in whole taka (never a float, no arithmetic on it here).
 */
final readonly class DoctorFee
{
    /**
     * @param  string  $speciality  the speciality's name in the language asked
     * @param  string  $kind  the kind of consult, as the fee schedule names it
     * @param  string  $mode  the mode of the consult (`video`, `audio`, ...), as the fee schedule names it
     * @param  int  $taka  whole taka, 0 or more
     */
    public function __construct(
        public string $speciality,
        public string $kind,
        public string $mode,
        public int $taka,
    ) {
        if ($taka < 0) {
            throw new InvalidArgumentException('DoctorFee: taka is whole taka, 0 or more.');
        }
    }

    /** @return array{speciality: string, kind: string, mode: string, taka: int} */
    public function toArray(): array
    {
        return ['speciality' => $this->speciality, 'kind' => $this->kind, 'mode' => $this->mode, 'taka' => $this->taka];
    }
}
