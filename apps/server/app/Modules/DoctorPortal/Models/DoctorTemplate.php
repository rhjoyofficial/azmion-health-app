<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\DoctorPortal\DoctorTemplateFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A doctor's own reusable block (spec/02 doctor_templates, FR-DPT-04): a prescription, advice text, a test set or a
 * note, one name per doctor and kind. doctor_id points at the Doctors module: a uuid attribute.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $doctor_id
 * @property string $kind
 * @property string $name
 * @property array<string, mixed> $body
 * @property int $use_count
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(DoctorTemplateFactory::class)]
final class DoctorTemplate extends Model
{
    /** @use HasFactory<DoctorTemplateFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'doctor_templates';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'body' => 'array',
            'use_count' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
