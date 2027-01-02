<?php

declare(strict_types=1);

namespace Database\Factories\Doctors;

use App\Core\Database\Casts\Bytea;
use App\Core\Ids\SystemActor;
use App\Core\Time\Clock;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A pending BMDC registration with its scanned file. The file row is written straight to `files`: the Core
 * FileStore owns real uploads, and a schema test needs only the row, not an object in storage.
 *
 * @extends Factory<DoctorCredential>
 */
final class DoctorCredentialFactory extends Factory
{
    protected $model = DoctorCredential::class;

    /** The statuses of a document that was verified once. */
    private const array CHECKED = ['verified', 'expired', 'superseded'];

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'doctor_id' => Doctor::factory(),
            'type' => 'bmdc_registration',
            'number' => fake()->numerify('A-#####'),
            'issued_on' => '2020-01-01',
            'expires_on' => '2030-12-31',
            'file_id' => fn (): string => self::sampleFileId(),
            'status' => 'pending',
            // The row says who checked it and when, or why it was refused, as the database asks for with each status.
            'verified_by' => fn (array $attributes): ?string => in_array($attributes['status'], self::CHECKED, true) ? SystemActor::ID : null,
            'verified_at' => fn (array $attributes): ?CarbonImmutable => in_array($attributes['status'], self::CHECKED, true) ? app(Clock::class)->now() : null,
            'check_note' => fn (array $attributes): ?string => $attributes['status'] === 'rejected' ? 'The scan could not be read.' : null,
        ];
    }

    /** A credential already checked by staff. */
    public function verified(): static
    {
        return $this->state(fn (array $attributes) => ['status' => 'verified']);
    }

    /** A files row for a sample credential scan (no object in storage). */
    public static function sampleFileId(): string
    {
        $id = (string) Str::uuid7();
        DB::table('files')->insert([
            // Made up here, so the scanner has nothing to say about it.
            'scan_state' => 'not_needed',
            'scan_next_at' => null,
            'id' => $id,
            'bucket' => 'clinical-docs',
            'object_key' => 'sample/credentials/'.$id.'.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 1024,
            'sha256' => Bytea::literal(random_bytes(32)),
            'encryption' => 'bucket',
        ]);

        return $id;
    }
}
