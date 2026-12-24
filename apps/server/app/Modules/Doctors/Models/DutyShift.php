<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use App\Modules\Doctors\Enums\ShiftStatus;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Foundation\Support\PermissionKeys;
use Carbon\CarbonImmutable;
use Database\Factories\Doctors\DutyShiftFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A duty roster shift (spec/02 duty_shifts, FR-DOC-05). Shift pay comes from the setting named in rate_setting_key.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 */
#[UseFactory(DutyShiftFactory::class)]
final class DutyShift extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<DutyShiftFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'duty_shifts';

    protected $guarded = [];

    /** @return array<string, AuditField> */
    public function auditFields(): array
    {
        return [
            'rate_setting_key' => AuditField::Clear,
        ];
    }

    /**
     * Route binding and lists. Staff who manage the roster see every shift; a doctor sees the published shifts with an own seat, never a draft.
     *
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, ?User $user): void
    {
        if (DoctorRows::staffHolds($user, PermissionKeys::DOCTOR_ROSTER_MANAGE)) {
            return;
        }

        $query->whereNotNull('published_at')
            ->whereIn('id', DutyShiftMember::query()->select('duty_shift_id')->whereIn('doctor_id', DoctorRows::ownIds($user)));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'hourly_rate_taka' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** A LIVE shift (decision 40): published, and planned or active. Everywhere the same two conditions. */
    public function isLive(): bool
    {
        return $this->published_at !== null
            && in_array($this->status, [ShiftStatus::Planned->value, ShiftStatus::Active->value], true);
    }

    /** Running at this moment: live and inside its times, by the clock and never by the status alone (decision 40). */
    public function isRunningAt(CarbonImmutable $now): bool
    {
        return $this->isLive() && $this->starts_at <= $now && $now < $this->ends_at;
    }

    /** @return BelongsTo<Speciality, $this> */
    public function speciality(): BelongsTo
    {
        return $this->belongsTo(Speciality::class, 'speciality_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<DutyShiftMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(DutyShiftMember::class, 'duty_shift_id');
    }

    /** @return HasMany<DutyShiftSwapRequest, $this> */
    public function swapRequests(): HasMany
    {
        return $this->hasMany(DutyShiftSwapRequest::class, 'duty_shift_id');
    }
}
