<?php

declare(strict_types=1);

namespace App\Modules\Booking\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\Booking\IntakeFormTemplateFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The questions asked before a consult (spec/02 intake_form_templates). speciality_id NULL = for every speciality;
 * one version number per speciality, the NULL group included (UNIQUE NULLS NOT DISTINCT). speciality_id points at
 * the Doctors module: a uuid attribute, not a relation.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(IntakeFormTemplateFactory::class)]
final class IntakeFormTemplate extends Model
{
    /** @use HasFactory<IntakeFormTemplateFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'intake_form_templates';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'questions' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<IntakeForm, $this> */
    public function forms(): HasMany
    {
        return $this->hasMany(IntakeForm::class, 'template_id');
    }
}
