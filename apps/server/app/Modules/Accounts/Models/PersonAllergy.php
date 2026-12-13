<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Accounts\PersonAllergyFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A known allergy (spec/02 person_allergies). substance_generic stays plain for the allergy check against medicine
 * generics (FR-RX-05); the reaction text is encrypted.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(PersonAllergyFactory::class)]
final class PersonAllergy extends Model
{
    /** @use HasFactory<PersonAllergyFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'person_allergies';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'reaction_enc' => 'encrypted',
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
}
