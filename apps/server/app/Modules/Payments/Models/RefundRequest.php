<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\Payments\RefundRequestFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "Please give me my money back" (plan-WP-13 decision 26). Not a refund: it caps nothing and touches no doctor. One open per
 * basket. An answer is a refund, or a sentence.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(RefundRequestFactory::class)]
final class RefundRequest extends Model
{
    /** @use HasFactory<RefundRequestFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'refund_requests';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Checkout, $this> */
    public function checkout(): BelongsTo
    {
        return $this->belongsTo(Checkout::class, 'checkout_id');
    }

    /** @return BelongsTo<Refund, $this> */
    public function refund(): BelongsTo
    {
        return $this->belongsTo(Refund::class, 'refund_id');
    }
}
