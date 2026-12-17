<?php

declare(strict_types=1);

namespace App\Modules\Services\Models;

use App\Core\Database\Casts\PgArray;
use App\Core\Database\ModuleRecord;
use Database\Factories\Services\InsuranceClaimFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An insurance claim for a booking or a service order (spec/02 insurance_claims, FR-SVC-08). The insurer is a partner
 * of kind insurer; created draft, the status only moves forward (plan-WP-05 R2, R13). document_file_ids name
 * Core files (array, no FK by design).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(InsuranceClaimFactory::class)]
final class InsuranceClaim extends Model
{
    /** @use HasFactory<InsuranceClaimFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'insurance_claims';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'claimed_taka' => 'integer',
            'approved_taka' => 'integer',
            'document_file_ids' => PgArray::class,
            'submitted_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Partner, $this> */
    public function insurer(): BelongsTo
    {
        return $this->belongsTo(Partner::class, 'insurer_partner_id');
    }

    /** @return BelongsTo<ServiceOrder, $this> */
    public function serviceOrder(): BelongsTo
    {
        return $this->belongsTo(ServiceOrder::class, 'service_order_id');
    }
}
