<?php

declare(strict_types=1);

namespace App\Core\Notify\Models;

use App\Core\Notify\NotifyChannel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One notification to one user (spec/02 notifications, FR-NTF-01, 02): the notification-centre entry and the record
 * of where else it went. Created by the Notifier only. The table key is (id, created_at); id alone is unique, and
 * code that knows created_at passes it too so PostgreSQL reads one monthly partition.
 *
 * @property string $id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property string $user_id
 * @property string|null $person_id
 * @property string $template_key
 * @property int $template_version
 * @property list<NotifyChannel> $channels
 * @property list<NotifyChannel> $delivered_channels
 * @property string|null $title
 * @property string $body_enc
 * @property array{type?: string, id?: string} $data
 * @property string|null $push_status
 * @property CarbonImmutable|null $read_at
 */
final class Notification extends Model
{
    use HasUuids;

    /** The format the job carries created_at in, and the one the database compares exactly (microseconds, UTC). */
    public const string TIME_FORMAT = 'Y-m-d H:i:s.uP';

    protected $guarded = [];

    protected $dateFormat = self::TIME_FORMAT;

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
            'read_at' => 'immutable_datetime',
            'template_version' => 'integer',
            'channels' => ChannelList::class,
            'delivered_channels' => ChannelList::class,
            // Laravel encrypted cast with the app key (spec/02 "*_enc"): the body may name a doctor or a medicine.
            'body_enc' => 'encrypted',
            'data' => 'array',
        ];
    }
}
