<?php

declare(strict_types=1);

namespace App\Modules\Web\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Web\AppVersionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * The latest and the lowest supported version of one app on one platform (spec/02 app_versions, FR-WEB-05, 08).
 * Apps call it at start; below the minimum they show "please update". The database keeps versions as x.y.z and the
 * minimum not above the latest (compared as numbers), one row per app and platform, and store links on https.
 * The setting `app.min_version` holds the same fact for the 426 middleware only (plan-WP-05 R21; WP-15 reconciles).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $app
 * @property string $platform
 * @property string $latest_version
 * @property string $min_supported_version
 * @property string|null $store_url
 * @property string|null $notes_en
 * @property string|null $notes_bn
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(AppVersionFactory::class)]
final class AppVersion extends Model
{
    /** @use HasFactory<AppVersionFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'app_versions';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
