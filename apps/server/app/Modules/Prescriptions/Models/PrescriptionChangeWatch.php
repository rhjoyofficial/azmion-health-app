<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Prescriptions\PrescriptionChangeWatchFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A change or a cancel that somebody of the patient's side has to open (plan-WP-17 decision 26). A row for each of the two.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $version_id
 * @property string $what
 * @property CarbonImmutable $told_at
 * @property CarbonImmutable|null $opened_at
 * @property string|null $opened_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(PrescriptionChangeWatchFactory::class)]
final class PrescriptionChangeWatch extends Model
{
    /** @use HasFactory<PrescriptionChangeWatchFactory> */
    use HasFactory, ModuleRecord;

    public const string CHANGED = 'changed';

    public const string CANCELLED = 'cancelled';

    protected $table = 'prescription_change_watch';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'told_at' => 'immutable_datetime',
            'opened_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
