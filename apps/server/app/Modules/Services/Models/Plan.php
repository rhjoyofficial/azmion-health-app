<?php

declare(strict_types=1);

namespace App\Modules\Services\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\Services\PlanFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A family or corporate plan (spec/02 plans, FR-SVC-07). `benefits` follow the package rule (plan-WP-05 R3).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(PlanFactory::class)]
final class Plan extends Model
{
    /** @use HasFactory<PlanFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'plans';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'price_taka' => 'integer',
            'period_days' => 'integer',
            'max_members' => 'integer',
            'benefits' => 'array',
            'is_active' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<PlanSubscription, $this> */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(PlanSubscription::class, 'plan_id');
    }
}
