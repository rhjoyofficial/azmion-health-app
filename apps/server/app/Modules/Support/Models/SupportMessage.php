<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Support\SupportMessageFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One message in a support thread (spec/02 support_messages). APPEND-ONLY: the database refuses UPDATE, DELETE and
 * TRUNCATE. Text (encrypted), a file, or both; file_id points at the Core files table (a uuid attribute).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $thread_id
 * @property string $sender_user_id
 * @property string $sender_side
 * @property string|null $body_enc
 * @property string|null $file_id
 * @property CarbonImmutable $sent_at
 * @property CarbonImmutable $created_at
 */
#[UseFactory(SupportMessageFactory::class)]
final class SupportMessage extends Model
{
    /** @use HasFactory<SupportMessageFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'support_messages';

    protected $guarded = [];

    // Append-only: no updated_at column.
    public const UPDATED_AT = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'body_enc' => 'encrypted',
            'sent_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<SupportThread, $this> */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(SupportThread::class, 'thread_id');
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }
}
