<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Prescriptions\MedicineInteractionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A known interaction between two generics (spec/02 medicine_interactions, FR-RX-05), one row per pair
 * (generic_a < generic_b).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $generic_a
 * @property string $generic_b
 * @property string $severity
 * @property string $text_en
 * @property bool $is_sample
 * @property string|null $entered_by
 * @property string|null $confirmed_by
 * @property string|null $ended_by
 * @property string|null $end_confirmed_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(MedicineInteractionFactory::class)]
final class MedicineInteraction extends Model
{
    /** @use HasFactory<MedicineInteractionFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'medicine_interactions';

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
