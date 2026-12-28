<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Payments\CheckoutLineFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a checkout: a positive charge or a negative discount (spec/02 checkout_lines). payee_id is
 * polymorphic (doctor, partner or platform): a uuid attribute.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $checkout_id
 * @property string $kind
 * @property string $description
 * @property int $amount_taka
 * @property string $vat_class
 * @property string|null $payee_type
 * @property string|null $payee_id
 * @property string|null $patient_due_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(CheckoutLineFactory::class)]
final class CheckoutLine extends Model
{
    /** @use HasFactory<CheckoutLineFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'checkout_lines';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amount_taka' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Checkout, $this> */
    public function checkout(): BelongsTo
    {
        return $this->belongsTo(Checkout::class, 'checkout_id');
    }
}
