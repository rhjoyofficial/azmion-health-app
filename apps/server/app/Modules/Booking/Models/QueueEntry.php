<?php

declare(strict_types=1);

namespace App\Modules\Booking\Models;

use App\Core\Database\Casts\PgArray;
use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Booking\QueueEntryFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A paid instant booking waiting for a duty doctor (spec/02 queue_entries, FR-BKG-03, lead RT-06): offered to one
 * free doctor at a time; declined_doctor_ids are never offered it again. An offered entry always has an expiry.
 * duty_shift_id, speciality_id and the doctor columns point at the Doctors module, refund_id at refunds (WP-04):
 * uuid attributes, not relations.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $booking_id
 * @property string|null $duty_shift_id
 * @property string $speciality_id
 * @property CarbonImmutable $entered_at
 * @property int $priority
 * @property string $status a word of QueueStatus
 * @property string|null $offered_doctor_id
 * @property CarbonImmutable|null $offer_expires_at
 * @property string|null $offered_by the supervisor who sent the offer; empty: the runner
 * @property list<string> $declined_doctor_ids
 * @property string|null $assigned_doctor_id
 * @property CarbonImmutable|null $assigned_at
 * @property string|null $assigned_how
 * @property CarbonImmutable|null $ended_at
 * @property CarbonImmutable $max_wait_until
 * @property CarbonImmutable|null $attention_at when the supervisor was told that this patient waits and nobody is there
 * @property int|null $estimated_wait_s
 */
#[UseFactory(QueueEntryFactory::class)]
final class QueueEntry extends Model
{
    /** @use HasFactory<QueueEntryFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'queue_entries';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'entered_at' => 'immutable_datetime',
            'priority' => 'integer',
            'offer_expires_at' => 'immutable_datetime',
            'declined_doctor_ids' => PgArray::class,
            'assigned_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'attention_at' => 'immutable_datetime',
            'max_wait_until' => 'immutable_datetime',
            'estimated_wait_s' => 'integer',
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
