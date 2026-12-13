<?php

declare(strict_types=1);

namespace App\Modules\Booking\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\Booking\VoiceNoteFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A voice note a patient records for the doctor before the consult (spec/02 voice_notes, FR-BKG-08), 1 to 600
 * seconds (hard ceiling; the working limit is a setting). file_id points at Core files, summary_draft_id at
 * ai_drafts (WP-05): uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(VoiceNoteFactory::class)]
final class VoiceNote extends Model
{
    /** @use HasFactory<VoiceNoteFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'voice_notes';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'duration_s' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Booking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class, 'booking_id');
    }
}
