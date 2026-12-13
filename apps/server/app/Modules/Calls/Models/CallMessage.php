<?php

declare(strict_types=1);

namespace App\Modules\Calls\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Calls\CallMessageFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A chat message or file sent during a consult (spec/02 call_messages, FR-CALL-06, 07). APPEND-ONLY: the database
 * refuses UPDATE, DELETE and TRUNCATE. file_id points at Core files: a uuid attribute.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $consult_id
 * @property string $sender_user_id
 * @property string|null $body_enc
 * @property string|null $file_id
 * @property CarbonImmutable $sent_at
 * @property CarbonImmutable $created_at
 */
#[UseFactory(CallMessageFactory::class)]
final class CallMessage extends Model
{
    /** @use HasFactory<CallMessageFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'call_messages';

    protected $guarded = [];

    protected $hidden = ['body_enc'];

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

    /** @return BelongsTo<Consult, $this> */
    public function consult(): BelongsTo
    {
        return $this->belongsTo(Consult::class, 'consult_id');
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }
}
