<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Prescriptions\IngredientGroupFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * "amoxicillin belongs to the penicillins" (plan-WP-17 decision 16): for allergies that name a group.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $group_name
 * @property string $ingredient_id
 * @property string $source
 * @property string|null $decision_id
 * @property string|null $end_decision_id
 * @property bool $is_sample
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(IngredientGroupFactory::class)]
final class IngredientGroup extends Model
{
    /** @use HasFactory<IngredientGroupFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'ingredient_groups';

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
}
