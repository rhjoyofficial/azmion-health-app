<?php

declare(strict_types=1);

namespace App\Modules\Booking\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Booking\IntakeFormFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A patient's answers to the intake questions of one booking (spec/02 intake_forms, FR-BKG-07). The answers are a
 * JSON object, stored encrypted (answers_enc, RT-20).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(IntakeFormFactory::class)]
final class IntakeForm extends Model
{
    /** @use HasFactory<IntakeFormFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'intake_forms';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'answers_enc' => 'encrypted:array',
            'submitted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Booking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class, 'booking_id');
    }

    /** @return BelongsTo<IntakeFormTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(IntakeFormTemplate::class, 'template_id');
    }

    /** @return BelongsTo<User, $this> */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }
}
