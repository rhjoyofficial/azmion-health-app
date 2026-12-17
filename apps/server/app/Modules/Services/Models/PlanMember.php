<?php

declare(strict_types=1);

namespace App\Modules\Services\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\Services\PlanMemberFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person covered by a plan subscription (spec/02 plan_members). The database refuses more active members than the
 * plan's max_members (plan-WP-05 decision 10); removed_at is set once.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(PlanMemberFactory::class)]
final class PlanMember extends Model
{
    /** @use HasFactory<PlanMemberFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'plan_members';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'added_at' => 'immutable_datetime',
            'removed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<PlanSubscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(PlanSubscription::class, 'subscription_id');
    }
}
