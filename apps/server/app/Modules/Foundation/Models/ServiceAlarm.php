<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Foundation\ServiceAlarmFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A service that had stopped, from the first red look to the last (FR-FND-07, plan-WP-26 part 26g). One open alarm for each service.
 * Plain model (plan-WP-03 decision 8): no business rule here; Foundation\Watch owns the rules.
 *
 * @property string $id
 * @property string $service
 * @property string|null $detail
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $told_at the last time it was told
 * @property CarbonImmutable|null $ended_at
 * @property CarbonImmutable|null $seen_at
 * @property string|null $seen_by
 */
#[UseFactory(ServiceAlarmFactory::class)]
final class ServiceAlarm extends Model
{
    /** @use HasFactory<ServiceAlarmFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'service_alarms';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime',
            'told_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'seen_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function seenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seen_by');
    }
}
