<?php

declare(strict_types=1);

namespace App\Modules\Perks\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\Perks\CustomerTypeFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A Bionic customer type and the extra tokens it earns on shop purchases (spec/02 customer_types, FR-BNC-06, CR-09).
 * At most one type is the default.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(CustomerTypeFactory::class)]
final class CustomerType extends Model
{
    /** @use HasFactory<CustomerTypeFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'customer_types';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'token_earn_bp' => 'integer',
            'is_default' => 'boolean',
            'rules' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<BionicCustomer, $this> */
    public function customers(): HasMany
    {
        return $this->hasMany(BionicCustomer::class, 'customer_type_key', 'key');
    }
}
