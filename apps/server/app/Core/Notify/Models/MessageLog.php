<?php

declare(strict_types=1);

namespace App\Core\Notify\Models;

use App\Core\Database\Casts\Bytea;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\SmsByNotice;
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

    /**
     * The message with this number at this company; another one may use the same number.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOfService(Builder $query, string $service, string $number): void
    {
        $query->where('provider', $service)->where('provider_ref', $number);
    }

    /**
     * Must arrive, has ended without it, and nobody was told yet (plan-WP-15 decision 7). Not what we did not want to send any
     * more. Whatever was once unknown counts as unknown, also when the second try ended for another reason.
     *
     * @param  Builder<self>  $query
     */
    public function scopeNeedsFollowUp(Builder $query): void
    {
        $query->where('must_arrive', true)->whereNull('followed_up_at')
            ->whereIn('status', ['skipped', 'failed', 'unknown'])
            ->where(fn (Builder $why) => $why->where('status', 'failed')
                // While a second try may still come, it has not ended.
                ->orWhere(fn (Builder $silent) => $silent->where('status', 'unknown')->whereNull('due_at'))
                ->orWhere(fn (Builder $kept) => $kept->where('status', 'skipped')
                    ->where(fn (Builder $word) => $word->whereIn('reason', ['no_service', 'day_limit', 'person_limit', 'too_late', SmsByNotice::OFF])->orWhereLike('reason', 'after_unknown_%'))));
    }

    /** It has ended, nobody got it, and that is news: not what we did not want to send any more. */
    public function endedWithoutArriving(): bool
    {
        return $this->status === 'failed' || ($this->status === 'unknown' && $this->due_at === null)
            || ($this->status === 'skipped' && (in_array($this->reason, ['no_service', 'day_limit', 'person_limit', 'too_late', SmsByNotice::OFF, 'sample'], true) || str_starts_with((string) $this->reason, 'after_unknown_')));
    }

    public function about(): ?MessageAbout
    {
        return $this->about_type === null || $this->about_id === null ? null : new MessageAbout($this->about_type, $this->about_id);
    }

    /** Eloquent's save() would update by id alone and visit every month; this names the row's own. */
    public function saveExactly(): void
    {
        $changes = $this->getDirty();
        if ($changes !== []) {
            self::query()->exactly($this->id, $this->createdAtText())->toBase()->update($changes);
            $this->syncChanges();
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
