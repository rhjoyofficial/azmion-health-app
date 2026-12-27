<?php

declare(strict_types=1);

namespace App\Core\Notify\Models;

use App\Core\Database\Casts\Bytea;
use Carbon\CarbonImmutable;
use Database\Factories\Core\MessageLogFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One SMS or email (spec/02 message_logs, K6, FR-ACC-01, FR-NTF-03, plan-WP-15 decisions 1 and 2): the order, the state
 * and the proof in one row. `Outbox` writes it, the job `SendMessage` takes it; nobody else moves its state, and the
 * database lets it move one way only. The number is kept as a blind index (to_hash, 32 bytes) and a masked form;
 * to_enc holds a number that is no login, sealed and only until the row has ended. The body is encrypted, and empty for a
 * code outside sample mode. The table is partitioned monthly on created_at and keyed by (id, created_at); code that knows
 * created_at passes it too (scopeExactly).
 *
 * @property string $id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property string $channel
 * @property string $pot
 * @property string $circle
 * @property string|null $user_id
 * @property string|null $person_id
 * @property string|null $about_type
 * @property string|null $about_id
 * @property string|null $once_key
 * @property string|null $notification_id
 * @property CarbonImmutable|null $notification_at
 * @property string|null $to_hash
 * @property string|null $to_masked
 * @property string|null $to_enc
 * @property string $template_key
 * @property int|null $template_version
 * @property string|null $body_enc
 * @property int|null $parts
 * @property string|null $provider
 * @property string|null $provider_ref
 * @property string $status
 * @property string|null $reason
 * @property int $attempts
 * @property int $again_after_unknown
 * @property CarbonImmutable|null $due_at
 * @property CarbonImmutable|null $valid_until
 * @property CarbonImmutable|null $claimed_at
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $delivered_at
 * @property bool $must_arrive
 * @property CarbonImmutable|null $followed_up_at
 */
#[UseFactory(MessageLogFactory::class)]
final class MessageLog extends Model
{
    /** @use HasFactory<MessageLogFactory> */
    use HasFactory, HasUuids;

    protected $table = 'message_logs';

    protected $guarded = [];

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /**
     * This row only, in its own partition.
     *
     * @param  Builder<self>  $query
     */
    public function scopeExactly(Builder $query, string $id, string $createdAt): void
    {
        $query->where('id', $id)->where('created_at', $createdAt);
    }

    /** Eloquent's save() would update by id alone and visit every month; this names the row's own. */
    public function saveExactly(): void
    {
        $changes = $this->getDirty();
        if ($changes !== []) {
            self::query()->exactly($this->id, $this->createdAtText())->toBase()->update($changes);
            $this->syncOriginal();
        }
    }

    public function createdAtText(): string
    {
        return $this->created_at->utc()->format($this->dateFormat);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            // HMAC-SHA256 blind index of the number or address (spec/02 "*_hash").
            'to_hash' => Bytea::class,
            // Laravel encrypted cast with the app key (spec/02 "*_enc").
            'body_enc' => 'encrypted',
            'to_enc' => 'encrypted',
            'notification_at' => 'immutable_datetime',
            'due_at' => 'immutable_datetime',
            'valid_until' => 'immutable_datetime',
            'claimed_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
            'followed_up_at' => 'immutable_datetime',
            'template_version' => 'integer',
            'parts' => 'integer',
            'attempts' => 'integer',
            'again_after_unknown' => 'integer',
            'must_arrive' => 'boolean',
        ];
    }
}
