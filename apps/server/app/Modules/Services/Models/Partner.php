<?php

declare(strict_types=1);

namespace App\Modules\Services\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\Casts\PgArray;
use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Services\PartnerFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A partner that fulfils services: a lab, pharmacy, nursing or physio service, clinic, hospital or insurer
 * (spec/02 partners, FR-SVC-05, 09). `kind` never changes (plan-WP-05 R13); upazila_id names an upazila and every
 * element of `areas_served` is an upazila (areas belong to the Admin module: uuid attributes).
 * `commission_bp` is our share of this partner's orders; null: the setting services.commission_bp (plan-WP-22 decision 20).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $kind
 * @property string $name
 * @property string|null $upazila_id
 * @property list<string> $areas_served
 * @property string|null $phone
 * @property string|null $address
 * @property string $status
 * @property bool $is_sample
 * @property int|null $commission_bp
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(PartnerFactory::class)]
final class Partner extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<PartnerFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'partners';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'areas_served' => PgArray::class,
            'is_sample' => 'boolean',
            'commission_bp' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** A business, not a person: its name and the places it goes to may stand in the audit log. */
    public function auditFields(): array
    {
        return ['name' => AuditField::Clear, 'kind' => AuditField::Clear, 'areas_served' => AuditField::Clear, 'commission_bp' => AuditField::Clear];
    }

    /** @return HasMany<PartnerUser, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(PartnerUser::class, 'partner_id');
    }

    /** @return HasMany<PartnerService, $this> */
    public function services(): HasMany
    {
        return $this->hasMany(PartnerService::class, 'partner_id');
    }

    /** @return HasMany<ServiceOrder, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(ServiceOrder::class, 'partner_id');
    }
}
