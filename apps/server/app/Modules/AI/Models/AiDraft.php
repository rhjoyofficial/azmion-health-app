<?php

declare(strict_types=1);

namespace App\Modules\AI\Models;

use App\Core\Database\Casts\Bytea;
use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\AI\AiDraftFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An AI draft for a doctor to review: brief, SOAP, prescription, care plan, OCR extract, voice-note summary
 * (spec/02 ai_drafts, FR-AID-01, 04, 05). Nothing from a draft reaches the patient until a doctor signs the final
 * record (FR-AID-04, an access rule of WP-20). The draft is about the consult's own patient (composite FK).
 * consult_id, person_id, for_doctor_id and reviewed_by_doctor_id point at other modules: uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string|null $consult_id
 * @property string $person_id
 * @property string $kind
 * @property string $ai_job_id
 * @property string $status
 * @property string|null $content_enc null once the words were deleted
 * @property CarbonImmutable|null $words_deleted_at
 * @property string|null $for_doctor_id the doctor whose eyes it was made with
 * @property string|null $input_hash 32 raw bytes
 * @property string|null $reviewed_by_doctor_id
 * @property CarbonImmutable|null $reviewed_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(AiDraftFactory::class)]
final class AiDraft extends Model
{
    /** @use HasFactory<AiDraftFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'ai_drafts';

    protected $guarded = [];

    protected $hidden = ['content_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'input_hash' => Bytea::class,
            'content_enc' => 'encrypted',
            'reviewed_at' => 'immutable_datetime',
            'words_deleted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<AiJob, $this> */
    public function job(): BelongsTo
    {
        return $this->belongsTo(AiJob::class, 'ai_job_id');
    }

    /** @return HasMany<AiDraftItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(AiDraftItem::class, 'draft_id');
    }

    /** @return HasMany<AiDraftDiff, $this> */
    public function diffs(): HasMany
    {
        return $this->hasMany(AiDraftDiff::class, 'draft_id');
    }
}
