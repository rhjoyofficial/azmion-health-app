<?php

declare(strict_types=1);

namespace App\Modules\Booking\Models;

use App\Core\Database\Casts\PgArray;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Booking\DangerSignCheckFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The danger-sign questions answered before booking or AI chat (spec/02 danger_sign_checks, FR-BKG-11, FR-AIP-05),
 * with the rule set version used. person_id points at Accounts, rule_set_id at Core rule_sets: uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(DangerSignCheckFactory::class)]
final class DangerSignCheck extends Model
{
    /** @use HasFactory<DangerSignCheckFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'danger_sign_checks';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'ticked_sign_ids' => PgArray::class,
            'emergency_shown_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function checkedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by_user_id');
    }

    /** @return HasMany<Booking, $this> */
    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class, 'danger_check_id');
    }
}
