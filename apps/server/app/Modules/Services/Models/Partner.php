<?php

declare(strict_types=1);

namespace App\Modules\Services\Models;

use App\Core\Database\Casts\PgArray;
use App\Core\Database\ModuleRecord;
use Database\Factories\Services\PartnerFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A partner that fulfils services: a lab, pharmacy, nursing or physio service, clinic, hospital or insurer
 * (spec/02 partners, FR-SVC-05, 09). `kind` never changes (plan-WP-05 R13); upazila_id names an upazila and every
 * element of `areas_served` is an upazila (areas belong to the Admin module: uuid attributes).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(PartnerFactory::class)]
final class Partner extends Model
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
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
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
