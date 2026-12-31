<?php

declare(strict_types=1);

namespace App\Modules\AI\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\AI\AiChatMessageFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One message of a helper chat (spec/02 ai_chat_messages). APPEND-ONLY: the database refuses UPDATE and TRUNCATE, and
 * a DELETE outside the door of the retention. A refused answer carries its reason, and only a refused one does. danger_check_id and doctor_chat_id
 * point at other modules: uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $session_id
 * @property string $role
 * @property string|null $capability
 * @property string $body_enc
 * @property string|null $triage_class
 * @property bool $refused
 * @property string|null $refusal_reason
 * @property string|null $ai_job_id
 * @property string|null $danger_check_id
 * @property string|null $doctor_chat_id
 * @property string|null $client_key one press of the person: sent again it is the same line
 * @property string|null $source_type
 * @property string|null $source_id which approved text was shown
 * @property string|null $prescription_item_id the medicine it is about; its name is never in the words (MedicineLines)
 * @property CarbonImmutable $sent_at
 * @property CarbonImmutable $created_at
 */
#[UseFactory(AiChatMessageFactory::class)]
final class AiChatMessage extends Model
{
    /** @use HasFactory<AiChatMessageFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'ai_chat_messages';

    protected $guarded = [];

    protected $hidden = ['body_enc'];

    // Append-only: no updated_at column.
    public const UPDATED_AT = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'body_enc' => 'encrypted',
            'refused' => 'boolean',
            'sent_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<AiChatSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(AiChatSession::class, 'session_id');
    }

    /** @return BelongsTo<AiJob, $this> */
    public function job(): BelongsTo
    {
        return $this->belongsTo(AiJob::class, 'ai_job_id');
    }
}
