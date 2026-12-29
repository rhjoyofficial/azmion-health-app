<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One content of a medicine (plan-WP-17 decisions 4 and 10): `never_remote` = never by telemedicine.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $name
 * @property bool $never_remote
 * @property string|null $never_remote_source
 * @property string|null $law_group
 * @property string|null $decision_id
 * @property bool $is_sample
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(IngredientFactory::class)]
final class Ingredient extends Model
{
    /** @use HasFactory<IngredientFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'ingredients';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'never_remote' => 'boolean',
            'is_sample' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
