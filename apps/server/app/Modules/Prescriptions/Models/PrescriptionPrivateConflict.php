<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Prescriptions\PrescriptionPrivateConflictFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * What may not go together with a medicine the patient keeps private (plan-WP-17 decision 17). Only the patient's side reads it.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $item_id
 * @property string $hidden_item_id
 * @property bool $serious
 * @property CarbonImmutable|null $read_at
 * @property string|null $read_by
 * @property CarbonImmutable|null $shown_to_doctor_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(PrescriptionPrivateConflictFactory::class)]
final class PrescriptionPrivateConflict extends Model
{
    /** @use HasFactory<PrescriptionPrivateConflictFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'prescription_private_conflicts';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'serious' => 'boolean',
            'read_at' => 'immutable_datetime',
            'shown_to_doctor_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
