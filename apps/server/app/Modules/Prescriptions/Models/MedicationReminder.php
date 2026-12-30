<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Models;

use App\Core\Database\Casts\PgArray;
use App\Core\Database\Casts\PgIntegers;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Prescriptions\MedicationReminderFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Reminder times for one medicine of a signed prescription (spec/02 medication_reminders, FR-RX-10). person_id is
 * the prescription's patient (trigger) and points at Accounts: a uuid attribute. On which days it rings is asked of the database
 * function medication_reminder_rings_on(), which comes to the same days as DosePlan.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $person_id
 * @property string $prescription_item_id
 * @property list<string> $times_local
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property int $step_days
 * @property list<int>|null $week_days
 * @property int|null $month_day
 * @property int $minutes_before
 * @property bool $is_active
 * @property string|null $paused_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(MedicationReminderFactory::class)]
final class MedicationReminder extends Model
{
    /** @use HasFactory<MedicationReminderFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'medication_reminders';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'times_local' => PgArray::class,
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'step_days' => 'integer',
            'week_days' => PgIntegers::class,
            'month_day' => 'integer',
            'minutes_before' => 'integer',
            'is_active' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<PrescriptionItem, $this> */
    public function prescriptionItem(): BelongsTo
    {
        return $this->belongsTo(PrescriptionItem::class, 'prescription_item_id');
    }

    /** @return BelongsTo<User, $this> */
    public function pausedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paused_by');
    }
}
