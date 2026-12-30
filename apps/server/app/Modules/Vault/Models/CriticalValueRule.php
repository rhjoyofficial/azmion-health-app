<?php

declare(strict_types=1);

namespace App\Modules\Vault\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\Vault\CriticalValueRuleFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One critical limit of a lab value (spec/02 critical_value_rules, FR-VLT-09): rule data inside a rule set of kind
 * 'critical_values'. The database freezes it once its rule set leaves draft (plan-WP-04 decision 6).
 * rule_set_id points at Core rule_sets: uuid attribute, not a relation.
 * Plain model: no business rule here; the module's Actions own the rules.
 *
 * @property string|null $low_critical
 * @property string|null $high_critical
 */
#[UseFactory(CriticalValueRuleFactory::class)]
final class CriticalValueRule extends Model
{
    /** @use HasFactory<CriticalValueRuleFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'critical_value_rules';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'low_critical' => 'decimal:4',
            'high_critical' => 'decimal:4',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<CriticalAlert, $this> */
    public function alerts(): HasMany
    {
        return $this->hasMany(CriticalAlert::class, 'rule_id');
    }
}
