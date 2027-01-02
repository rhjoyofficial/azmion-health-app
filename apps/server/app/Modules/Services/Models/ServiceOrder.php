<?php

declare(strict_types=1);

namespace App\Modules\Services\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Services\ServiceOrderFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An order for a lab test, medicine, nursing or physio visit or a clinic visit (spec/02 service_orders, FR-SVC-01,
 * 03, 04, 10). Created requested; the status only moves forward (plan-WP-05 R2); never deleted. person_id,
 * prescription_version_id, consent_record_id and checkout_id point at other modules: uuid attributes.
 * `priced_at` fixes total and lines, `sent_at` is the border of the partner, a paid order ends only with `refund_bp`
 * (plan-WP-22, 022000).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $number
 * @property string $kind
 * @property string $person_id
 * @property string $ordered_by
 * @property string $partner_id
 * @property string|null $prescription_version_id
 * @property string|null $consent_record_id
 * @property string $status
 * @property string|null $step
 * @property CarbonImmutable|null $scheduled_for
 * @property string|null $address_enc
 * @property string|null $upazila_id
 * @property CarbonImmutable|null $wanted_from
 * @property CarbonImmutable|null $wanted_to
 * @property string|null $checkout_id
 * @property int $total_taka
 * @property CarbonImmutable|null $priced_at
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $pay_by
 * @property int|null $commission_bp
 * @property int $partner_share_taka
 * @property int $partner_back_taka
 * @property int|null $refund_bp
 * @property string|null $refund_reason
 * @property CarbonImmutable|null $refund_decided_at
 * @property CarbonImmutable|null $refund_settled_at
 * @property string|null $visitor_name_enc
 * @property string|null $visitor_phone_enc
 * @property CarbonImmutable|null $contact_hidden_at
 * @property CarbonImmutable|null $call_due_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(ServiceOrderFactory::class)]
final class ServiceOrder extends Model
{
    /** @use HasFactory<ServiceOrderFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'service_orders';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'scheduled_for' => 'immutable_datetime',
            'address_enc' => 'encrypted',
            'total_taka' => 'integer',
            'priced_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'pay_by' => 'immutable_datetime',
            'wanted_from' => 'immutable_datetime',
            'wanted_to' => 'immutable_datetime',
            'commission_bp' => 'integer',
            'partner_share_taka' => 'integer',
            'partner_back_taka' => 'integer',
            'refund_bp' => 'integer',
            'refund_decided_at' => 'immutable_datetime',
            'refund_settled_at' => 'immutable_datetime',
            'visitor_name_enc' => 'encrypted',
            'visitor_phone_enc' => 'encrypted',
            'contact_hidden_at' => 'immutable_datetime',
            'call_due_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Partner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class, 'partner_id');
    }

    /** @return BelongsTo<User, $this> */
    public function orderedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ordered_by');
    }

    /** @return HasMany<ServiceOrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ServiceOrderItem::class, 'order_id');
    }

    /** @return HasMany<ServiceOrderEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(ServiceOrderEvent::class, 'order_id');
    }
}
