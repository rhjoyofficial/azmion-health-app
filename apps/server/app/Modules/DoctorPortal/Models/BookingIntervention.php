<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\DoctorPortal\BookingInterventionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A doctor's emergency cancel, pass or reschedule of a booking (spec/02 booking_interventions, FR-DPT-09, CR-08).
 * A pass to a dearer doctor waits for the patient's decision (pending -> accepted, declined or lapsed, final after
 * that); a cheaper one credits the wallet through a refund that names this row as its cause. The doctor is the
 * booking's doctor when the row is written. Every reference points at another module: uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $booking_id
 * @property string $doctor_id
 * @property string $action
 * @property string $reason
 * @property string $acted_by_user_id
 * @property string $once_key
 * @property string|null $support_task_id
 * @property CarbonImmutable $old_start
 * @property CarbonImmutable|null $new_start
 * @property string|null $new_doctor_id
 * @property string|null $new_slot_id
 * @property int|null $old_fee_taka
 * @property int|null $new_fee_taka
 * @property int|null $fee_difference_taka
 * @property string $patient_decision
 * @property CarbonImmutable|null $decision_due_at
 * @property CarbonImmutable|null $decided_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(BookingInterventionFactory::class)]
final class BookingIntervention extends Model
{
    /** @use HasFactory<BookingInterventionFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'booking_interventions';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'old_fee_taka' => 'integer',
            'new_fee_taka' => 'integer',
            'fee_difference_taka' => 'integer',
            'old_start' => 'immutable_datetime',
            'new_start' => 'immutable_datetime',
            'decision_due_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
