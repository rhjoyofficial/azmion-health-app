<?php

declare(strict_types=1);

namespace App\Modules\Services\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Services\PlanSubscriptionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One bought plan, held by a login or a company (spec/02 plan_subscriptions). Created active; active -> expired |
 * cancelled; never deleted (plan-WP-05 R2).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(PlanSubscriptionFactory::class)]
final class PlanSubscription extends Model
{
    /** @use HasFactory<PlanSubscriptionFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'plan_subscriptions';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'benefits_snapshot' => 'array',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id');
    }

    /** @return BelongsTo<User, $this> */
    public function holder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'holder_user_id');
    }

    /** @return BelongsTo<CorporateAccount, $this> */
    public function corporateAccount(): BelongsTo
    {
        return $this->belongsTo(CorporateAccount::class, 'corporate_account_id');
    }

    /** @return HasMany<PlanMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(PlanMember::class, 'subscription_id');
    }
}
