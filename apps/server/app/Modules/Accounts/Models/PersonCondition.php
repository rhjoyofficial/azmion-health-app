<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Accounts\PersonConditionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A health condition of a person (spec/02 person_conditions). The code (ICD-11) is plain, the text encrypted.
 * consult_id is a plain uuid until the consults table exists (WP-04).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property CarbonImmutable|null $onset_on
 */
#[UseFactory(PersonConditionFactory::class)]
final class PersonCondition extends Model
{
    /** @use HasFactory<PersonConditionFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'person_conditions';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'text_enc' => 'encrypted',
            'onset_on' => 'immutable_date',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Person, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'person_id');
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /**
     * Written by a person or their family, not in a consult (plan-WP-08 decision 9). The table has no `source` column:
     * a row of a consult, or of a doctor's or staff login, is the clinical record's and read-only on patient screens.
     */
    public function isFromPatient(): bool
    {
        return $this->consult_id === null && $this->recorder?->account_kind === 'patient';
    }
}
