<?php

declare(strict_types=1);

namespace App\Modules\Calls\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Calls\CallQualityStatFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Call quality of one participant for one minute (spec/02 call_quality_stats, FR-CALL-10). PARTITIONED monthly on
 * `minute`: the table key is (id, minute), id alone is unique; code that knows the minute passes it too, so
 * PostgreSQL reads one partition. No foreign keys (plan-WP-04 decision 3): call_participant_id and consult_id are
 * plain uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property CarbonImmutable $minute
 * @property string $call_participant_id
 * @property string $consult_id
 * @property int|null $bitrate_kbps
 * @property int|null $packet_loss_pm
 * @property int|null $rtt_ms
 * @property string|null $quality
 * @property bool $video_on
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(CallQualityStatFactory::class)]
final class CallQualityStat extends Model
{
    /** @use HasFactory<CallQualityStatFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'call_quality_stats';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'minute' => 'immutable_datetime',
            'bitrate_kbps' => 'integer',
            'packet_loss_pm' => 'integer',
            'rtt_ms' => 'integer',
            'video_on' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
