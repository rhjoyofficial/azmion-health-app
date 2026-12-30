<?php

declare(strict_types=1);

namespace App\Modules\Booking\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Booking\ReferralFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A referral or second opinion from one consult to a doctor or a speciality (spec/02 referrals, FR-BKG-09); the
 * database needs at least one target. The reason is encrypted. from_consult_id points at consults (WP-04), the
 * doctor and speciality columns at Doctors, consent_record_id at Accounts: uuid attributes, not relations.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property CarbonImmutable $expires_at the first moment at which it counts no more (2026_12_30_012050)
 * @property CarbonImmutable|null $decided_at when the patient's side answered
 */
#[UseFactory(ReferralFactory::class)]
final class Referral extends Model
{
    /** @use HasFactory<ReferralFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'referrals';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'reason_enc' => 'encrypted',
            'expires_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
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
