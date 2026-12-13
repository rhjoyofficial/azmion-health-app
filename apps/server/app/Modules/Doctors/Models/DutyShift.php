<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Doctors\DutyShiftFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A duty roster shift (spec/02 duty_shifts, FR-DOC-05). Shift pay comes from the setting named in rate_setting_key.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(DutyShiftFactory::class)]
final class DutyShift extends Model
{
    /** @use HasFactory<DutyShiftFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'duty_shifts';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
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
}
