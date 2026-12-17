<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Prescriptions\PrescriptionShareFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A signed prescription version sent to a pharmacy the patient chose (spec/02 prescription_shares, FR-RX-13,
 * BR-05), on the patient's own consent. partner_id and service_order_id point at WP-05 tables, consent_record_id
 * at Accounts: uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $version_id
 * @property string $partner_id
 * @property string $consent_record_id
 * @property string $shared_by
 * @property CarbonImmutable $shared_at
 * @property string|null $service_order_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(PrescriptionShareFactory::class)]
final class PrescriptionShare extends Model
{
    /** @use HasFactory<PrescriptionShareFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'prescription_shares';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'shared_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<PrescriptionVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(PrescriptionVersion::class, 'version_id');
    }

    /** @return BelongsTo<User, $this> */
    public function sharedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shared_by');
    }
}
