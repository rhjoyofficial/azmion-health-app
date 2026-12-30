<?php

declare(strict_types=1);

namespace App\Modules\AI\Models;

use App\Core\Database\Casts\PgArray;
use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\AI\AiDraftItemFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One item of an AI draft with its confidence and the transcript lines behind it (spec/02 ai_draft_items,
 * FR-AID-06). decision records what the doctor did with it.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $draft_id
 * @property string $section
 * @property string $item_key
 * @property string $text_enc
 * @property int $confidence_bp
 * @property list<string> $source_segment_ids
 * @property string|null $source_type with source_id: the form, voice note or record behind a line of the brief
 * @property string|null $source_id
 * @property list<string> $flags
 * @property array<string, mixed>|null $structured_enc
 * @property string|null $decision
 * @property CarbonImmutable|null $decided_at
 * @property int $sort
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(AiDraftItemFactory::class)]
final class AiDraftItem extends Model
{
    /** @use HasFactory<AiDraftItemFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'ai_draft_items';

    protected $guarded = [];

    protected $hidden = ['text_enc', 'structured_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'text_enc' => 'encrypted',
            'structured_enc' => 'encrypted:array',
            'flags' => PgArray::class,
            'decided_at' => 'immutable_datetime',
            'confidence_bp' => 'integer',
            'source_segment_ids' => PgArray::class,
            'sort' => 'integer',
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
