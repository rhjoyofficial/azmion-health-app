<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Directory\DoctorCard;
use App\Core\Directory\DoctorFee;
use App\Core\Directory\DoctorProfile;
use App\Core\Directory\PublicDoctorDirectory;
use App\Core\Time\Clock;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/** The doctors of DoctorDirectoryContract for the reference ArrayDoctorDirectory: kept in memory, no database row. */
final class ArrayDoctorWorld implements DoctorDirectoryWorld
{
    private readonly ArrayDoctorDirectory $directory;

    private int $made = 0;

    public function __construct()
    {
        $this->directory = new ArrayDoctorDirectory(app(Clock::class));
    }

    public function directory(): PublicDoctorDirectory
    {
        return $this->directory;
    }

    public function publicDoctor(string $name, ?CarbonInterface $nextFreeAt, ?string $sex = null): string
    {
        $profile = self::profile($name, $nextFreeAt, ++$this->made, $sex);
        $this->directory->add($profile);

        return $profile->card->id;
    }

    public function hiddenDoctors(): array
    {
        $hidden = [];
        foreach (['not approved yet', 'suspended'] as $why) {
            $profile = self::profile('Hidden Doctor', DoctorDirectoryContract::at('+30 minutes'), ++$this->made);
            $this->directory->add($profile, public: false);
            $hidden[$why] = $profile->card->id;
        }

        return $hidden;
    }

    /** A full sample profile: every field of the contract filled, so page tests can show the full state. */
    public static function profile(string $name, ?CarbonInterface $nextFreeAt, int $number = 1, ?string $sex = null): DoctorProfile
    {
        return new DoctorProfile(
            new DoctorCard(
                id: (string) Str::uuid7(),
                name: $name,
                title: 'Dr.',
                photoUrl: null,
                photoSmallUrl: null,
                specialities: ['Medicine', 'Cardiology'],
                qualificationLine: 'MBBS, FCPS (Medicine)',
                bmdcNumber: 'SAMPLE-A-'.str_pad((string) $number, 5, '0', STR_PAD_LEFT),
                languages: ['bn', 'en'],
                sex: $sex ?? ($number % 2 === 0 ? 'male' : 'female'),
                feeFromTaka: 500 + 100 * ($number % 5),
                nextFreeAt: $nextFreeAt,
                isSample: true,
            ),
            bio: 'A sample doctor of the test suite.',
            qualifications: [
                ['degree' => 'MBBS', 'institute' => 'Dhaka Medical College', 'year' => 2010],
                ['degree' => 'FCPS (Medicine)', 'institute' => null, 'year' => null],
            ],
            fees: [new DoctorFee('Medicine', 'new', 'video', 500 + 100 * ($number % 5))],
        );
    }
}
