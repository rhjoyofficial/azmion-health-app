<?php

declare(strict_types=1);

namespace App\Modules\Vault\Models;

use App\Core\Database\ModuleRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One kind of value a person may type, with its one unit (plan-WP-18 decision 25, migration 018010). ObservationTypeSeeder writes the rows
 * from `database/data/observation-types.php`; nobody edits them in the app.
 *
 * @property string $id
 * @property string $code
 * @property string $label_bn
 * @property string $label_en
 * @property string $unit
 * @property string $value_group
 * @property string|null $plausible_min
 * @property string|null $plausible_max
 * @property bool $age_dependent
 * @property string $danger_limits
 */
final class ObservationType extends Model
{
    use ModuleRecord;

    protected $table = 'observation_types';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'plausible_min' => 'decimal:4',
            'plausible_max' => 'decimal:4',
            'age_dependent' => 'boolean',
            'is_active' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * What may be typed today, in the order of the form.
     *
     * @param  Builder<static>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true)->orderBy('sort_order')->orderBy('code');
    }

    /** Without a line in the danger list such a value cannot be saved, and the list cannot be published. */
    public function needsLimits(): bool
    {
        return $this->danger_limits === 'required';
    }

    public function label(string $locale): string
    {
        return (string) ($locale === 'en' ? $this->label_en : $this->label_bn);
    }
}
