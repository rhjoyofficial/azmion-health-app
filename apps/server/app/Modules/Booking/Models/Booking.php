<?php

declare(strict_types=1);

namespace App\Modules\Booking\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use App\Core\State\HasStateMachine;
use App\Models\User;
use App\Modules\Booking\Enums\BookingStatus;
use Carbon\CarbonImmutable;
use Database\Factories\Booking\BookingFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A consult booked for a person (spec/02 bookings, FR-BKG-01 to 04, 13). The database refuses a second live booking
 * on one slot (double-booking guard 2, partial UNIQUE on slot_id).
 * person_id, speciality_id, doctor_id and slot_id point at other modules (Accounts, Doctors): uuid attributes, not
 * relations (module rule). checkout_id, critical_alert_id, parent_consult_id, entitlement_usage_id and upazila_id
 * point at tables built in WP-04 and WP-05.
 * status stays plain text and moves only through transitionTo() (plan-WP-12 decision 21). Every status move writes the slot
 * row through bookings_slot_guard: an Action takes the slot before the booking (the lock order of the README).
 *
 * @property string $id
 * @property string $number
 * @property string $person_id
 * @property string $booked_by_user_id
 * @property bool $acting_for
 * @property string|null $assisted_by_user_id
 * @property string $kind
 * @property string|null $critical_alert_id
 * @property string $mode
 * @property string $label
 * @property string $speciality_id
 * @property string|null $doctor_id
 * @property string|null $slot_id
 * @property CarbonImmutable|null $scheduled_start
 * @property string $status
 * @property int $fee_taka
 * @property string|null $checkout_id
 * @property string|null $parent_consult_id
 * @property string|null $rescheduled_from_id
 * @property string|null $danger_check_id
 * @property string|null $entitlement_usage_id
 * @property string|null $upazila_id
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $cancelled_by
 * @property string|null $cancel_reason
 * @property CarbonImmutable|null $pay_by
 * @property string|null $fee_schedule_id
 * @property int|null $platform_fee_bp
 * @property array<string, mixed> $rules
 * @property CarbonImmutable|null $doctor_out_since
 * @property CarbonImmutable|null $doctor_out_called_at
 * @property string|null $doctor_out_called_by
 * @property int|null $refund_bp
 * @property string|null $refund_reason
 * @property CarbonImmutable|null $refund_decided_at
 * @property CarbonImmutable|null $refund_settled_at
 * @property string|null $refund_to
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(BookingFactory::class)]
final class Booking extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<BookingFactory> */
    use HasFactory, HasStateMachine, ModuleRecord;

    protected $table = 'bookings';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'acting_for' => 'boolean',
            'fee_taka' => 'integer',
            'platform_fee_bp' => 'integer',
            'refund_bp' => 'integer',
            'rules' => 'array',
            'scheduled_start' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'pay_by' => 'immutable_datetime',
            'doctor_out_since' => 'immutable_datetime',
            'doctor_out_called_at' => 'immutable_datetime',
            'refund_decided_at' => 'immutable_datetime',
            'refund_settled_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * danger_check says only why the way was open (a clear check, or no list to ask from), never a sign.
     *
     * @return array<string, AuditField> cancel_reason is text a person typed: it stays a hash, as every undeclared text does
     */
    public function auditFields(): array
    {
        return array_fill_keys([
            'number', 'mode', 'label', 'acting_for', 'scheduled_start', 'pay_by', 'rules', 'doctor_out_since', 'refund_reason', 'refund_to', 'danger_check',
        ], AuditField::Clear);
    }

    /**
     * Plan-WP-12 decision 21. `expired` may still be paid late, `rescheduled` lasts for one transaction (a move), and an
     * assigned patient can go back to the line. What is not a key here is final.
     *
     * @return array<string, list<string>>
     */
    public function statusTransitions(): array
    {
        return [
            BookingStatus::PendingPayment->value => [
                BookingStatus::Confirmed->value, BookingStatus::InQueue->value, BookingStatus::Expired->value, BookingStatus::Cancelled->value,
            ],
            BookingStatus::Expired->value => [BookingStatus::Confirmed->value, BookingStatus::InQueue->value],
            BookingStatus::Confirmed->value => [
                BookingStatus::Rescheduled->value, BookingStatus::Cancelled->value, BookingStatus::NoShowPatient->value,
                BookingStatus::NoShowDoctor->value, BookingStatus::InCall->value,
            ],
            BookingStatus::Rescheduled->value => [BookingStatus::Confirmed->value],
            BookingStatus::InQueue->value => [BookingStatus::Assigned->value, BookingStatus::Cancelled->value],
            BookingStatus::Assigned->value => [
                BookingStatus::InQueue->value, BookingStatus::Cancelled->value, BookingStatus::NoShowPatient->value,
                BookingStatus::NoShowDoctor->value, BookingStatus::InCall->value,
            ],
            BookingStatus::InCall->value => [BookingStatus::Completed->value],
        ];
    }

    public function statusHistoryTable(): string
    {
        return 'booking_status_history';
    }

    /** @return BelongsTo<User, $this> */
    public function bookedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'booked_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assistedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assisted_by_user_id');
    }

    /** @return BelongsTo<Booking, $this> */
    public function rescheduledFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'rescheduled_from_id');
    }

    /** @return BelongsTo<DangerSignCheck, $this> */
    public function dangerCheck(): BelongsTo
    {
        return $this->belongsTo(DangerSignCheck::class, 'danger_check_id');
    }

    /** @return HasMany<BookingStatusHistory, $this> */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(BookingStatusHistory::class, 'booking_id');
    }

    /** @return HasMany<BookingMove, $this> */
    public function moves(): HasMany
    {
        return $this->hasMany(BookingMove::class, 'booking_id');
    }

    /** @return HasOne<QueueEntry, $this> */
    public function queueEntry(): HasOne
    {
        return $this->hasOne(QueueEntry::class, 'booking_id');
    }

    /** @return HasOne<IntakeForm, $this> */
    public function intakeForm(): HasOne
    {
        return $this->hasOne(IntakeForm::class, 'booking_id');
    }

    /** @return HasMany<VoiceNote, $this> */
    public function voiceNotes(): HasMany
    {
        return $this->hasMany(VoiceNote::class, 'booking_id');
    }

    /** @return HasMany<NoShowRecord, $this> */
    public function noShowRecords(): HasMany
    {
        return $this->hasMany(NoShowRecord::class, 'booking_id');
    }
}
