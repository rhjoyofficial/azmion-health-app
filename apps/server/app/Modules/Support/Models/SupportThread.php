<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Support\SupportThreadFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A support chat or call-back request (spec/02 support_threads, FR-NTF-05). person_id points at Accounts: a uuid
 * attribute, not a relation (module rule). One open conversation of each kind per login (plan-WP-15 decision 21).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(SupportThreadFactory::class)]
final class SupportThread extends Model
{
    /** @use HasFactory<SupportThreadFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'support_threads';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'preferred_call_at' => 'immutable_datetime',
            'urgent_at' => 'immutable_datetime',
            'urgent_seen_at' => 'immutable_datetime',
            'last_message_at' => 'immutable_datetime',
            'first_reply_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** @return HasMany<SupportMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(SupportMessage::class, 'thread_id');
    }
}
