<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use App\Modules\Payments\Contracts\PurposeFacts;
use Carbon\CarbonImmutable;
use Database\Factories\Payments\PatientDueFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A fee difference the patient kept as a due after a pass to a dearer doctor (spec/02 patient_dues, FR-PAY-11,
 * CR-08). It is paid inside a later checkout of the same person (composite FK) or waived. person_id and booking_id
 * point at other modules, booking_intervention_id at a WP-05 table, the entries at the Core ledger: uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $person_id
 * @property string $payer_user_id
 * @property string $booking_intervention_id
 * @property string $booking_id
 * @property int $amount_taka
 * @property string $status
 * @property string $raised_entry_id
 * @property string|null $paid_checkout_id
 * @property string|null $settled_entry_id
 * @property string|null $waived_by
 * @property string|null $waive_reason
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property string|null $in_checkout_id
 * @property int $netted_taka
 * @property int $owed_taka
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

    /**
     * The open dues that are paid together with this: every one of the person, or the ones it names.
     *
     * @return Builder<self>
     */
    public static function openWith(PurposeFacts $facts): Builder
    {
        return self::query()->where('person_id', $facts->personId)->where('status', 'open')
            ->when($facts->onlyDues !== null, static fn (Builder $query) => $query->whereKey($facts->onlyDues));
    }
}
