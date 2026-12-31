<?php

declare(strict_types=1);

namespace App\Modules\AI\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\AI\AiChatSessionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A patient helper chat about one person (spec/02 ai_chat_sessions, FR-AIP-01 to 06). highest_triage only rises
 * (normal < beyond_normal < danger; the database refuses a step down). person_id points at the Accounts module:
 * a uuid attribute.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $user_id
 * @property string $person_id
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable $last_message_at
 * @property 'normal'|'beyond_normal'|'danger' $highest_triage
 * @property CarbonImmutable|null $closed_at
 * @property CarbonImmutable|null $legal_hold_until
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(AiChatSessionFactory::class)]
final class AiChatSession extends Model
{
    /** @use HasFactory<AiChatSessionFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'ai_chat_sessions';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime',
            'last_message_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'legal_hold_until' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return HasMany<AiChatMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(AiChatMessage::class, 'session_id');
    }
}
