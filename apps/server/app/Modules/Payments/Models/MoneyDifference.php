<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\Payments\MoneyDifferenceFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something the bank, our rows and the books do not agree about (plan-WP-13 decision 41). One open row per kind and subject; a
 * person closes it with a note, or the next run finds both sides equal (`gone`).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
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
}
