<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Prescriptions\IngredientDecisionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One question about a content and the answer of a second person (plan-WP-17 decision 10). One yes serves one change.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $kind
 * @property string|null $name
 * @property string|null $ingredient_id
 * @property string|null $group_name
 * @property bool $holds_forbidden_name
 * @property string $reason
 * @property string $source
 * @property string $asked_by
 * @property CarbonImmutable $asked_at
 * @property string|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $answer
 * @property CarbonImmutable|null $used_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(IngredientDecisionFactory::class)]
final class IngredientDecision extends Model
{
    /** @use HasFactory<IngredientDecisionFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'ingredient_decisions';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'holds_forbidden_name' => 'boolean',
            'asked_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'used_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Ingredient, $this> */
    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class, 'ingredient_id');
    }
}
