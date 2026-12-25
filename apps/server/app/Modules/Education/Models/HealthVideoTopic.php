<?php

declare(strict_types=1);

namespace App\Modules\Education\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Education\HealthVideoTopicFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A topic that groups health videos (spec/02 health_video_topics, FR-EDU-01), keyed by a stable lower snake case code.
 * A topic a video points at cannot be removed (RESTRICT); turning it off is `is_active`. Sample topics carry the key
 * prefix `sample_` (plan-WP-05 decision 27: the table has no is_sample column).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $key
 * @property string $name_en
 * @property string $name_bn
 * @property int $sort
 * @property bool $is_active
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(HealthVideoTopicFactory::class)]
final class HealthVideoTopic extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<HealthVideoTopicFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'health_video_topics';

    protected $guarded = [];

    /** @return array<string, AuditField> */
    public function auditFields(): array
    {
        return array_fill_keys(['key', 'name_bn', 'name_en', 'sort', 'is_active'], AuditField::Clear);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'sort' => 'integer',
            'is_active' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<HealthVideo, $this> */
    public function videos(): HasMany
    {
        return $this->hasMany(HealthVideo::class, 'topic_id');
    }
}
