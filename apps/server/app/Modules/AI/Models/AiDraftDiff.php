<?php

declare(strict_types=1);

namespace App\Modules\AI\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\AI\AiDraftDiffFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The comparison of an AI draft with the record the doctor signed (spec/02 ai_draft_diffs, FR-AID-07).
 * final_type / final_id name that record (polymorphic, no FK by design, plan-WP-05 decision 4).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $draft_id
 * @property string $final_type
 * @property string $final_id
 * @property array<string, mixed>|null $diff_enc null once the words were deleted
 * @property int $kept_count
 * @property int $edited_count
 * @property int $removed_count
 * @property int $added_count
 * @property CarbonImmutable $computed_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(AiDraftDiffFactory::class)]
final class AiDraftDiff extends Model
{
    /** @use HasFactory<AiDraftDiffFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'ai_draft_diffs';

    protected $guarded = [];

    protected $hidden = ['diff_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'diff_enc' => 'encrypted:array',
            'kept_count' => 'integer',
            'edited_count' => 'integer',
            'removed_count' => 'integer',
            'added_count' => 'integer',
            'computed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<AiDraft, $this> */
    public function draft(): BelongsTo
    {
        return $this->belongsTo(AiDraft::class, 'draft_id');
    }
}
