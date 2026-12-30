<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Prescriptions\PrescriptionStartFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * "I have the medicine": the first day of a whole paper, as the patient's side said it (plan-WP-17 decision 37).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $version_id
 * @property CarbonImmutable $starts_on
 * @property string $said_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(PrescriptionStartFactory::class)]
final class PrescriptionStart extends Model
{
    /** @use HasFactory<PrescriptionStartFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'prescription_starts';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['starts_on' => 'immutable_date', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
