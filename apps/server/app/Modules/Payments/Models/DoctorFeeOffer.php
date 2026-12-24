<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Foundation\Support\PermissionKeys;
use Carbon\CarbonImmutable;
use Database\Factories\Payments\DoctorFeeOfferFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One offer in the talk about a doctor's fee (plan-WP-11 decision 30). The rows ARE the history both sides read, so the
 * database freezes them: an open offer takes its answer and nothing else.
 * doctor_id and speciality_id point at the Doctors module: uuid attributes, not relations (module rule).
 *
 * @property string $id
 * @property string $thread_id the first offer of the exchange; that one names itself
 * @property string $doctor_id
 * @property string $speciality_id
 * @property string $booking_kind
 * @property string $mode
 * @property string $made_by_side `doctor` or `admin`
 * @property string $made_by
 * @property int $fee_taka whole taka
 * @property CarbonImmutable|null $applies_from a Dhaka day
 * @property string|null $note
 * @property string $status
 * @property string|null $answered_by
 * @property CarbonImmutable|null $answered_at
 * @property string|null $answer_reason
 * @property string|null $fee_schedule_id
 * @property CarbonImmutable|null $fee_withdrawn_at
 * @property string|null $fee_withdrawn_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(DoctorFeeOfferFactory::class)]
final class DoctorFeeOffer extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<DoctorFeeOfferFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'doctor_fee_offers';

    protected $guarded = [];

    /** @return array<string, AuditField> */
    public function auditFields(): array
    {
        return [
            'booking_kind' => AuditField::Clear,
            'mode' => AuditField::Clear,
            'made_by_side' => AuditField::Clear,
            'applies_from' => AuditField::Clear,
            'note' => AuditField::Personal,
            'answer_reason' => AuditField::Personal,
        ];
    }

    /**
     * Route binding and lists. Staff who change payment settings; a login sees the offers of its own doctor row.
     *
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, ?User $user): void
    {
        if (DoctorRows::staffHolds($user, PermissionKeys::PAYMENT_SETTINGS_CHANGE)) {
            return;
        }

        $query->whereIn('doctor_id', DoctorRows::ownIds($user));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'fee_taka' => 'integer',
            'applies_from' => 'immutable_date',
            'answered_at' => 'immutable_datetime',
            'fee_withdrawn_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function maker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'made_by');
    }

    /** @return BelongsTo<User, $this> */
    public function answerer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'answered_by');
    }

    /** @return BelongsTo<FeeSchedule, $this> */
    public function feeSchedule(): BelongsTo
    {
        return $this->belongsTo(FeeSchedule::class, 'fee_schedule_id');
    }

    /** @return HasMany<DoctorFeeOffer, $this> */
    public function thread(): HasMany
    {
        return $this->hasMany(self::class, 'thread_id', 'thread_id');
    }
}
