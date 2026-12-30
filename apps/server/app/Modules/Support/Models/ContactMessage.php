<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Database\Casts\Bytea;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Support\ContactMessageFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A message of the public contact page (plan-WP-15 decision 32): written without a login, so the number in it is only what
 * somebody typed. What was written never changes (015025). video_id points at Videos: a uuid attribute (module rule).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $number
 * @property string $topic
 * @property int $place
 * @property string $name_enc
 * @property string|null $phone_enc
 * @property string|null $phone_hash
 * @property string|null $email_enc
 * @property string $body_enc
 * @property string|null $video_id
 * @property string $locale
 * @property bool $is_sample
 * @property string $status
 * @property CarbonImmutable|null $urgent_at
 * @property CarbonImmutable|null $urgent_seen_at
 * @property string|null $urgent_seen_by
 * @property string|null $assigned_to
 * @property CarbonImmutable $due_at
 * @property CarbonImmutable|null $late_told_at
 * @property CarbonImmutable|null $handed_over_at
 * @property string|null $outcome_note_enc
 * @property CarbonImmutable|null $done_at
 * @property string|null $done_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(ContactMessageFactory::class)]
final class ContactMessage extends Model
{
    /** @use HasFactory<ContactMessageFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'contact_messages';

    protected $guarded = [];

    protected $hidden = ['phone_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'name_enc' => 'encrypted',
            'phone_enc' => 'encrypted',
            'phone_hash' => Bytea::class,
            'email_enc' => 'encrypted',
            'body_enc' => 'encrypted',
            'outcome_note_enc' => 'encrypted',
            'is_sample' => 'boolean',
            'due_at' => 'immutable_datetime',
            'urgent_at' => 'immutable_datetime',
            'urgent_seen_at' => 'immutable_datetime',
            'late_told_at' => 'immutable_datetime',
            'handed_over_at' => 'immutable_datetime',
            'done_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }
}
