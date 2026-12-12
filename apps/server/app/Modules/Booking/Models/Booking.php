<?php

declare(strict_types=1);

namespace App\Modules\Booking\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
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
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(BookingFactory::class)]
final class Booking extends Model
{
    /** @use HasFactory<BookingFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'bookings';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'acting_for' => 'boolean',
            'fee_taka' => 'integer',
            'scheduled_start' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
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
