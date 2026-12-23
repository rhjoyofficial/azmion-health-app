<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Directory\PublicDoctorDirectory;
use Carbon\CarbonInterface;

/**
 * What DoctorDirectoryContract asks of the caller: the binding under test, and the doctors its rules need. The
 * contract test seeds no doctor itself; each binding knows how its own doctors are made (the Doctors module's
 * adapter writes rows and slots; the reference ArrayDoctorWorld keeps them in memory).
 */
interface DoctorDirectoryWorld
{
    /** The binding under test, reading the doctors this world made. */
    public function directory(): PublicDoctorDirectory;

    /**
     * Makes one doctor a guest may see (BR-03) and returns its public id. The name is stored exactly as given, the
     * title kept apart. `$nextFreeAt` is the doctor's only free time (a UTC moment after the clock's now), or null
     * for a doctor with no free time at all. `$sex` is `female`, `male` or `other`; null leaves it to the world, which
     * takes `female` or `male`.
     */
    public function publicDoctor(string $name, ?CarbonInterface $nextFreeAt, ?string $sex = null): string;

    /**
     * Makes one doctor for EVERY reason a doctor is not public in this binding (not approved yet, suspended,
     * a credential out of date, not bookable ...) and returns their ids by reason. At least one. Each of them has a
     * free time, a speciality, a language and a sex, so only the reason keeps it out of the list and the options.
     *
     * @return non-empty-array<string, string> reason => id
     */
    public function hiddenDoctors(): array;
}
