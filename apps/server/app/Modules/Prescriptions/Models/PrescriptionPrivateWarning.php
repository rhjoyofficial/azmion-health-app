<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Prescriptions\PrescriptionPrivateWarningFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The words behind a warning about a medicine that the patient keeps private and has shown to one doctor (plan-WP-17 decision 17): what this
 * doctor read and answered. WarningRows writes it, ReadPrivateWarnings alone gives it out.
 *
 * @property string $warning_id
 * @property string $version_id
 * @property string $conflict_id
 * @property string $detail_enc
 * @property string|null $reason_enc
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(PrescriptionPrivateWarningFactory::class)]
final class PrescriptionPrivateWarning extends Model
{
    /** @use HasFactory<PrescriptionPrivateWarningFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'prescription_private_warnings';

    protected $primaryKey = 'warning_id';

    protected $guarded = [];

    protected $hidden = ['detail_enc', 'reason_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['detail_enc' => 'encrypted', 'reason_enc' => 'encrypted', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<PrescriptionPrivateConflict, $this> */
    public function conflict(): BelongsTo
    {
        return $this->belongsTo(PrescriptionPrivateConflict::class, 'conflict_id');
    }
}
