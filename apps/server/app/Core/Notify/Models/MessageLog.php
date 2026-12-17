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
 * One SMS or email handed to a provider (spec/02 message_logs, K6, FR-ACC-01, FR-NTF-03): the SMS and email log
 * screens. The number or address is kept only as a blind index (to_hash, 32 bytes) and a masked form; the body is
 * encrypted (an OTP body is shown on the log screen only in sample mode). The table is partitioned monthly on
 * created_at and keyed by (id, created_at); code that knows created_at passes it too (scopeExactly). The log channel
 * is wired to this table in WP-15 (plan-WP-04 decision 10). Plain model: the Notify tool owns the rules.
 *
 * @property string $id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property string $channel
 * @property string $to_hash
 * @property string $to_masked
 * @property string $template_key
 * @property string $body_enc
 * @property string $provider
 * @property string $status
 * @property string|null $provider_ref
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
        ];
    }
}
