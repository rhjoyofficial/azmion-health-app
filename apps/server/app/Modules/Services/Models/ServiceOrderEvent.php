<?php

declare(strict_types=1);

namespace App\Modules\Services\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Services\ServiceOrderEventFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One status move of a service order (spec/02 service_order_events). APPEND-ONLY: the database refuses UPDATE,
 * DELETE and TRUNCATE.
 * A step inside "in progress" is a row too: from and to are the same status, `step` names it (plan-WP-22, 022000).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $order_id
 * @property string|null $from_status
 * @property string $to_status
 * @property string|null $step
 * @property string|null $by_user_id
 * @property string|null $note
 * @property CarbonImmutable $at
 */
#[UseFactory(ServiceOrderEventFactory::class)]
final class ServiceOrderEvent extends Model
{
    /** @use HasFactory<ServiceOrderEventFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'service_order_events';

    protected $guarded = [];

    // Append-only: no updated_at column.
    public const UPDATED_AT = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<ServiceOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ServiceOrder::class, 'order_id');
    }

    /** @return BelongsTo<User, $this> */
    public function byUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'by_user_id');
    }
}
