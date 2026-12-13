<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Prescriptions\MedicineRuleFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row of a medicine rule list (spec/02 medicine_rules, FR-RX-03, FR-ADM-03): rule data of a 'medicine_rules'
 * rule set, frozen by the database once the set leaves draft (plan-WP-04 decision 6). rule_set_id points at the
 * Core rule sets: a uuid attribute.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $rule_set_id
 * @property string $match_type
 * @property string|null $generic_name
 * @property string|null $medicine_id
 * @property string $list_tag
 * @property array<string, mixed> $applies_when
 * @property string $on_violation
 * @property string|null $reason_en
 * @property string|null $reason_bn
 * @property string|null $note
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(MedicineRuleFactory::class)]
final class MedicineRule extends Model
{
    /** @use HasFactory<MedicineRuleFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'medicine_rules';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'applies_when' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Medicine, $this> */
    public function medicine(): BelongsTo
    {
        return $this->belongsTo(Medicine::class, 'medicine_id');
    }
}
