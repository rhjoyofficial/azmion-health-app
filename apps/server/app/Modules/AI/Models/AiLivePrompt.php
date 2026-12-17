<?php

declare(strict_types=1);

namespace App\Modules\AI\Models;

use App\Core\Database\Casts\PgArray;
use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\AI\AiLivePromptFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A live hint shown to the doctor during a call (spec/02 ai_live_prompts, FR-AID-03). The job that made it is a
 * job of the same consult (composite FK). consult_id points at the Calls module: a uuid attribute.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $consult_id
 * @property string $ai_job_id
 * @property string $kind
 * @property string $text_enc
 * @property list<string> $source_segment_ids
 * @property CarbonImmutable $shown_at
 * @property CarbonImmutable|null $dismissed_at
 * @property bool|null $used
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(AiLivePromptFactory::class)]
final class AiLivePrompt extends Model
{
    /** @use HasFactory<AiLivePromptFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'ai_live_prompts';

    protected $guarded = [];

    protected $hidden = ['text_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'text_enc' => 'encrypted',
            'source_segment_ids' => PgArray::class,
            'shown_at' => 'immutable_datetime',
            'dismissed_at' => 'immutable_datetime',
            'used' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<AiJob, $this> */
    public function job(): BelongsTo
    {
        return $this->belongsTo(AiJob::class, 'ai_job_id');
    }
}
