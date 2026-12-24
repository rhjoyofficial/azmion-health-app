<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Doctors\DoctorConsentRecordFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A doctor said yes to a text, or took it back (plan-WP-11 decision 9). Read it through Support\DoctorConsentStatus.
 * consent_document_id points at the Accounts module: a uuid attribute, not a relation (module rule).
 * APPEND-ONLY, as doctor_status_history.
 */
#[UseFactory(DoctorConsentRecordFactory::class)]
final class DoctorConsentRecord extends Model
{
    /** @use HasFactory<DoctorConsentRecordFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'doctor_consent_records';

    protected $guarded = [];

    // Append-only: no updated_at column.
    public const UPDATED_AT = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'recorded_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Doctor, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'doctor_id');
    }

    /** @return BelongsTo<User, $this> */
    public function givenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'given_by_user_id');
    }
}
