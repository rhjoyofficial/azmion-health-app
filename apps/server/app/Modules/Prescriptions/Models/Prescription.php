<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Prescriptions\PrescriptionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A prescription of a consult (spec/02 prescriptions, FR-RX-01, 06): its number, its QR token and the pointer to its
 * current version. The database ties it to the consult's patient and doctor (composite FKs) and never lets the
 * consult, person, doctor, number or QR token change. consult_id, person_id and doctor_id point at other modules:
 * uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $consult_id
 * @property string $person_id
 * @property string $doctor_id
 * @property string $number
 * @property string $status
 * @property string|null $current_version_id
 * @property string $qr_token
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(PrescriptionFactory::class)]
final class Prescription extends Model
{
    /** @use HasFactory<PrescriptionFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'prescriptions';

    /** One that ended with its health record and stays only for an order is on no page and in no list any more. */
    protected static function booted(): void
    {
        self::addGlobalScope('not_emptied', static fn (Builder $papers) => $papers->whereNull('prescriptions.emptied_at'));
    }

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<PrescriptionVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(PrescriptionVersion::class, 'prescription_id');
    }

    /** @return BelongsTo<PrescriptionVersion, $this> */
    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(PrescriptionVersion::class, 'current_version_id');
    }
}
