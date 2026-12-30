<?php

declare(strict_types=1);

namespace App\Modules\AI\Models;

use App\Core\Database\Casts\Bytea;
use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\AI\AiJobFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One AI call: brief, transcript, draft, OCR, helper answer, triage (spec/02 ai_jobs). subject_type / subject_id
 * name the thing it worked on (polymorphic, no FK by design, plan-WP-05 decision 4); consult_id points at the
 * Calls module: a uuid attribute. A finished job (succeeded, failed, unavailable, switched_off) has finished_at.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $kind
 * @property string $capability the switch it hangs on
 * @property string $vendor_id
 * @property string|null $model
 * @property string|null $consult_id
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property string $status
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property int|null $input_tokens
 * @property int|null $output_tokens
 * @property int|null $audio_seconds
 * @property string|null $error a code, never a sentence
 * @property string|null $prompt_version
 * @property string|null $input_hash 32 raw bytes
 * @property int $cost_usd_micros
 * @property int|null $latency_ms
 * @property int $runs
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(AiJobFactory::class)]
final class AiJob extends Model
{
    /** @use HasFactory<AiJobFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'ai_jobs';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'input_hash' => Bytea::class,
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'audio_seconds' => 'integer',
            'cost_usd_micros' => 'integer',
            'latency_ms' => 'integer',
            'runs' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<AiVendor, $this> */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(AiVendor::class, 'vendor_id');
    }

    /** @return HasMany<AiDraft, $this> */
    public function drafts(): HasMany
    {
        return $this->hasMany(AiDraft::class, 'ai_job_id');
    }

    /** @return HasMany<AiLivePrompt, $this> */
    public function livePrompts(): HasMany
    {
        return $this->hasMany(AiLivePrompt::class, 'ai_job_id');
    }
}
