<?php

declare(strict_types=1);

namespace Database\Factories\Doctors;

use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorCredentialFile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Page 1 of a new document; the file row is a picture in the vault, with no object behind it.
 *
 * @extends Factory<DoctorCredentialFile>
 */
final class DoctorCredentialFileFactory extends Factory
{
    protected $model = DoctorCredentialFile::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'credential_id' => DoctorCredential::factory(),
            'file_id' => fn (): string => DoctorCredentialFactory::sampleFileId(),
            'sort' => 1,
        ];
    }
}
