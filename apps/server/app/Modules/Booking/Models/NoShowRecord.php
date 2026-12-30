<?php

declare(strict_types=1);

namespace App\Modules\Booking\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Booking\NoShowRecordFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A patient or doctor who did not show up for a booking (spec/02 no_show_records, FR-BKG-12), with the setting
 * values the rule used; one record per booking and party. refund_id points at refunds (WP-04), journal_entry_id at
 * the Core ledger: uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $booking_id
 * @property 'patient'|'doctor' $party
 * @property CarbonImmutable $detected_at
 * @property array<string, int> $rule_snapshot
 * @property int $fee_taka
 * @property CarbonImmutable|null $overridden_at
 * @property string|null $overridden_by
 * @property string|null $override_reason
 */
#[UseFactory(NoShowRecordFactory::class)]
final class NoShowRecord extends Model
{
    /** @use HasFactory<NoShowRecordFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'no_show_records';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'detected_at' => 'immutable_datetime',
            'rule_snapshot' => 'array',
            'fee_taka' => 'integer',
            'overridden_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Booking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class, 'booking_id');
    }
}
