<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\DoctorPortal\DoctorChatMessageFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One message of a doctor chat (spec/02 doctor_chat_messages). APPEND-ONLY: the database refuses UPDATE, DELETE and
 * TRUNCATE. A doctor's reply carries the doctor's name and BMDC number as written at sending (BMDC 7.4); the body
 * is encrypted. file_id points at Core files: a uuid attribute.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $chat_id
 * @property string $sender_side
 * @property string|null $sender_user_id
 * @property string|null $doctor_name_snapshot
 * @property string|null $bmdc_snapshot
 * @property string|null $body_enc
 * @property string|null $file_id
 * @property CarbonImmutable $sent_at
 * @property CarbonImmutable $created_at
 */
#[UseFactory(DoctorChatMessageFactory::class)]
final class DoctorChatMessage extends Model
{
    /** @use HasFactory<DoctorChatMessageFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'doctor_chat_messages';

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

    /** @return BelongsTo<DoctorChat, $this> */
    public function chat(): BelongsTo
    {
        return $this->belongsTo(DoctorChat::class, 'chat_id');
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }
}
