<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Payments\PatientDueFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A fee difference the patient kept as a due after a pass to a dearer doctor (spec/02 patient_dues, FR-PAY-11,
 * CR-08). It is paid inside a later checkout of the same person (composite FK) or waived. person_id and booking_id
 * point at other modules, booking_intervention_id at a WP-05 table, the entries at the Core ledger: uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(PatientDueFactory::class)]
final class PatientDue extends Model
{
    /** @use HasFactory<PatientDueFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'patient_dues';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amount_taka' => 'integer',
            'netted_taka' => 'integer',
            'owed_taka' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payer_user_id');
    }

    /** @return BelongsTo<Checkout, $this> */
    public function paidCheckout(): BelongsTo
    {
        return $this->belongsTo(Checkout::class, 'paid_checkout_id');
    }

    /** @return BelongsTo<User, $this> */
    public function waivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'waived_by');
    }
}
