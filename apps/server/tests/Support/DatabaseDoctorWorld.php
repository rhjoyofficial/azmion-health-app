<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Directory\PublicDoctorDirectory;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Doctors\Support\DoctorDirectoryAdapter;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;

/** The doctors of DoctorDirectoryContract as rows, read by the adapter of the Doctors module (plan-WP-11 decision 48). */
final class DatabaseDoctorWorld implements DoctorDirectoryWorld
{
    private ?Speciality $speciality = null;

    public function __construct()
    {
        if (DB::table('setting_definitions')->doesntExist()) {
            (new SettingDefinitionSeeder)->run();
        }
    }

    public function directory(): PublicDoctorDirectory
    {
        return app(DoctorDirectoryAdapter::class);
    }

    public function publicDoctor(string $name, ?CarbonInterface $nextFreeAt, ?string $sex = null): string
    {
        return $this->doctor(['full_name' => $name, ...($sex === null ? [] : ['sex' => $sex])], $nextFreeAt)->id;
    }

    public function hiddenDoctors(): array
    {
        $soon = DoctorDirectoryContract::at('+30 minutes');

        return array_map(fn (array $values): string => $this->doctor(['full_name' => 'Hidden Doctor', 'is_bookable' => false, ...$values], $soon)->id, [
            'a draft' => ['status' => 'draft'],
            'not approved yet' => ['status' => 'applied'],
            'rejected' => ['status' => 'rejected'],
            'suspended' => ['status' => 'suspended'],
            'left' => ['status' => 'left'],
            'hidden by the office' => ['status' => 'approved', 'is_hidden' => true, 'credentials_valid_until' => '2030-12-31'],
            'the registration is out of date' => ['status' => 'approved', 'credentials_valid_until' => '2026-12-31'],
        ]);
    }

    /** @param  array<string, mixed>  $values */
    public function doctor(array $values = [], ?CarbonInterface $nextFreeAt = null, ?Speciality $speciality = null): Doctor
    {
        $doctor = Doctor::factory()->create($values);
        FeeFixtures::practises($doctor, $speciality ?? $this->speciality ??= Speciality::factory()->create(), primary: true);
        if ($nextFreeAt !== null) {
            self::free($doctor, $nextFreeAt);
        }

        return $doctor;
    }

    /**
     * A free time of half an hour, written without the calendar.
     *
     * @param  list<string>  $modes
     */
    public static function free(Doctor $doctor, CarbonInterface|string $at, array $modes = ['video', 'audio'], string $status = 'open'): string
    {
        $start = CarbonImmutable::parse($at, 'UTC');

        return (string) DB::table('slots')->insertGetId([
            'doctor_id' => $doctor->id, 'speciality_id' => FeeFixtures::primary($doctor), 'modes' => '{'.implode(',', $modes).'}', 'status' => $status,
            'starts_at' => $start->format('Y-m-d H:i:s.uP'), 'ends_at' => $start->addMinutes(30)->format('Y-m-d H:i:s.uP'),
        ]);
    }
}
