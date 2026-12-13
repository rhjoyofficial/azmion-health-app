<?php

declare(strict_types=1);

namespace App\Modules\Services\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\Services\CorporateAccountFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A company that buys plans for its people (spec/02 corporate_accounts).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(CorporateAccountFactory::class)]
final class CorporateAccount extends Model
{
    /** @use HasFactory<CorporateAccountFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'corporate_accounts';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_sample' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<PlanSubscription, $this> */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(PlanSubscription::class, 'corporate_account_id');
    }
}
