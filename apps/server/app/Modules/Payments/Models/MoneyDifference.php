<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Payments\MoneyDifferenceFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something the bank, our rows and the books do not agree about (plan-WP-13 decision 41). One open row per kind and subject; a
 * person closes it with a note, or the next run finds both sides equal (`gone`).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $kind
 * @property string|null $payment_id
 * @property string|null $refund_id
 * @property string|null $settlement_row_id
 * @property string|null $ledger_account_id
 * @property string|null $invoice_id
 * @property string|null $wallet_payout_id
 * @property int|null $expected_paisa
 * @property int|null $found_paisa
 * @property CarbonImmutable $found_at
 * @property CarbonImmutable $last_seen_at
 * @property string $status
 * @property string|null $solved_by
 * @property CarbonImmutable|null $solved_at
 * @property string|null $note
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(MoneyDifferenceFactory::class)]
final class MoneyDifference extends Model
{
    /** @use HasFactory<MoneyDifferenceFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'money_differences';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'expected_paisa' => 'integer',
            'found_paisa' => 'integer',
            'found_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
            'solved_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }

    /** @return BelongsTo<Refund, $this> */
    public function refund(): BelongsTo
    {
        return $this->belongsTo(Refund::class, 'refund_id');
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }
}
