<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Payments\FeeScheduleFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A price for a speciality, booking kind and mode, optionally for one doctor, valid over a time range (spec/02
 * fee_schedules, BR-08, FR-DOC-07). The database refuses two prices for the same thing at the same time (EXCLUDE).
 * speciality_id and doctor_id point at the Doctors module: uuid attributes, not relations (module rule).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $speciality_id
 * @property string|null $doctor_id null: the price of the speciality for every doctor without an own one
 * @property string $booking_kind
 * @property string $mode
 * @property int $fee_taka whole taka
 * @property CarbonImmutable $valid_from
 * @property CarbonImmutable|null $valid_to
 */
#[UseFactory(FeeScheduleFactory::class)]
final class FeeSchedule extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<FeeScheduleFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'fee_schedules';

    protected $guarded = [];

    /**
     * A price is public: the log says it in clear.
     *
     * @return array<string, AuditField>
     */
    public function auditFields(): array
    {
        return [
            'fee_taka' => AuditField::Clear,
            'booking_kind' => AuditField::Clear,
            'mode' => AuditField::Clear,
            'valid_from' => AuditField::Clear,
        ];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'fee_taka' => 'integer',
            'platform_fee_bp' => 'integer',
            'valid_from' => 'immutable_datetime',
            'valid_to' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
