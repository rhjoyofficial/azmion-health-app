<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Models;

use App\Core\Database\Casts\PgArray;
use App\Core\Database\ModuleRecord;
use Database\Factories\Doctors\ScheduleTemplateFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A weekly working block of a doctor (spec/02 schedule_templates, FR-DOC-04). weekday is ISO (1 = Monday);
 * start_time and end_time are Asia/Dhaka wall-clock strings ('09:00:00'); slot generation converts to UTC.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(ScheduleTemplateFactory::class)]
final class ScheduleTemplate extends Model
{
    /** @use HasFactory<ScheduleTemplateFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'schedule_templates';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'weekday' => 'integer',
            'slot_minutes' => 'integer',
            'modes' => PgArray::class,
            'valid_from' => 'immutable_date',
            'valid_to' => 'immutable_date',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Doctor, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'doctor_id');
    }

    /** @return BelongsTo<Speciality, $this> */
    public function speciality(): BelongsTo
    {
        return $this->belongsTo(Speciality::class, 'speciality_id');
    }

    /** @return HasMany<Slot, $this> */
    public function slots(): HasMany
    {
        return $this->hasMany(Slot::class, 'generated_from_template_id');
    }
}
