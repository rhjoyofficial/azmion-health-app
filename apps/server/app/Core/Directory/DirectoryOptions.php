<?php

declare(strict_types=1);

namespace App\Core\Directory;

use InvalidArgumentException;

/**
 * What the filters of the public doctor list offer (PublicDoctorDirectory::options): only what is in use among
 * public doctors, so a visitor never picks a value that can only give an empty list.
 */
final readonly class DirectoryOptions
{
    /**
     * @param  list<array{slug: string, name: string}>  $specialities  only specialities with at least one public doctor; the name in the language asked
     * @param  list<string>  $languages  the language codes in use
     * @param  list<string>  $sexes  the sexes in use among `female` and `male`; `other` is never offered
     */
    public function __construct(
        public array $specialities,
        public array $languages,
        public array $sexes,
    ) {
        foreach ($specialities as $speciality) {
            if (array_keys($speciality) !== ['slug', 'name']) {
                throw new InvalidArgumentException('DirectoryOptions: a speciality is exactly slug, name.');
            }
        }
    }

    /** The options of a directory with no doctor in it. */
    public static function none(): self
    {
        return new self([], [], []);
    }
}
