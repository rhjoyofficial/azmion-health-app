<?php

declare(strict_types=1);

namespace Database\Factories\Web;

use App\Modules\Web\Models\AppVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the patient app on Android, latest 1.2.0, minimum 1.0.0, a Play Store link. One row per app and platform:
 * a second default row in one test needs another app or platform.
 *
 * @extends Factory<AppVersion>
 */
final class AppVersionFactory extends Factory
{
    protected $model = AppVersion::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'app' => 'patient_app',
            'platform' => 'android',
            'latest_version' => '1.2.0',
            'min_supported_version' => '1.0.0',
            'store_url' => 'https://play.google.com/store/apps/details?id=sample.dorodi.patient',
            'notes_en' => 'Sample release notes',
            'notes_bn' => 'নমুনা রিলিজ নোট',
        ];
    }
}
