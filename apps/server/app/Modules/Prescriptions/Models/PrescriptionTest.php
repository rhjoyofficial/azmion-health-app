<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Prescriptions\PrescriptionTestFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A test ordered in a prescription version (spec/02 prescription_tests, FHIR ServiceRequest).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $version_id
 * @property string|null $test_code
 * @property string $test_name
 * @property string|null $note
 * @property int $sort
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(PrescriptionTestFactory::class)]
final class PrescriptionTest extends Model
{
    /** @use HasFactory<PrescriptionTestFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'prescription_tests';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'sort' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<PrescriptionVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(PrescriptionVersion::class, 'version_id');
    }
}
