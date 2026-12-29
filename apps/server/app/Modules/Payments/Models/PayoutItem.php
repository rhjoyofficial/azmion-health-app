<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Payments\PayoutItemFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One payment inside a payout run (spec/02 payout_items). It pays exactly its request's doctor and amount
 * (composite FK), is created only for an approved request in a draft run, and is paid only once its run is approved
 * (plan-WP-04 R2). The account is a copy of the day the batch was made (plan-WP-13 decision 40): encrypted, whole only for finance. A paid item
 * that came back stays "paid", with `returned_at`. doctor_id, journal_entry_id and return_entry_id: uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $payout_run_id
 * @property string $withdrawal_request_id
 * @property string $doctor_id
 * @property int $amount_taka
 * @property string $method
 * @property string|null $reference
 * @property string $status
 * @property string|null $journal_entry_id
 * @property string|null $account_enc PayoutAccount as text
 * @property string|null $account_last4
 * @property string|null $marked_by
 * @property CarbonImmutable|null $marked_at
 * @property CarbonImmutable|null $returned_at
 * @property string|null $return_entry_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(PayoutItemFactory::class)]
final class PayoutItem extends Model
{
    /** @use HasFactory<PayoutItemFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'payout_items';

    protected $guarded = [];

    protected $hidden = ['account_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amount_taka' => 'integer',
            'account_enc' => 'encrypted',
            'marked_at' => 'immutable_datetime',
            'returned_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<PayoutRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(PayoutRun::class, 'payout_run_id');
    }

    /** @return BelongsTo<WithdrawalRequest, $this> */
    public function withdrawalRequest(): BelongsTo
    {
        return $this->belongsTo(WithdrawalRequest::class, 'withdrawal_request_id');
    }
}
