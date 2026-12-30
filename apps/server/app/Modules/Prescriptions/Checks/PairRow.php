<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Checks;

/** Two contents that do not go together. The names are in the order of the alphabet, as the table keeps them. */
final readonly class PairRow
{
    /** @param  'minor'|'moderate'|'major'  $severity */
    public function __construct(public string $id, public string $a, public string $b, public string $severity, public string $textEn, public ?string $textBn) {}

    public function isSerious(): bool
    {
        return $this->severity === 'major';
    }

    /**
     * @param  list<string>  $these  names of contents
     * @param  list<string>  $those
     */
    public function joins(array $these, array $those): bool
    {
        return (in_array($this->a, $these, true) && in_array($this->b, $those, true))
            || (in_array($this->b, $these, true) && in_array($this->a, $those, true));
    }
}
