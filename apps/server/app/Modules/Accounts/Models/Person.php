<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use App\Modules\Accounts\Support\SwitchedOff;
use Carbon\CarbonImmutable;
use Database\Factories\Accounts\PersonFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A patient profile: an adult with a login or a dependant without one (spec/02 persons, DR-01).
 * A trigger keeps user_id on patient logins only. deleted_at is a plain column, not Laravel soft deletes:
 * the profile's records stay and the module's Actions decide what a removed profile still shows.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property CarbonImmutable|null $birth_date
 * @property CarbonImmutable|null $of_age_on the 18th birthday of a child who was erased
 * @property CarbonImmutable|null $own_account_offer_at
 * @property CarbonImmutable|null $own_account_moved_at
 */
#[UseFactory(PersonFactory::class)]
final class Person extends Model
{
    /** @use HasFactory<PersonFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'persons';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'birth_date' => 'immutable_date',
            'of_age_on' => 'immutable_date',
            'completeness_pct' => 'integer',
            'is_sample' => 'boolean',
            'own_account_offer_at' => 'immutable_datetime',
            'own_account_moved_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
            'erased_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * A person who can be shown or picked: not removed, not erased and not switched off (CR-28). Every query that puts a
     * person in front of somebody else takes this scope and never filters by hand; a raw query takes the same text from
     * SwitchedOff::openSql(). tests/Architecture/RulesTest.php names the few files that look for the others on purpose.
     *
     * @param  Builder<static>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereRaw(SwitchedOff::openSql('persons'));
    }

    /**
     * A person who is still there: open() and the switched-off. Only for a row that must outlive the wait of a deletion
     * (whom something is shared with or hidden from, and the name in such a row); it never says that a record may be read.
     *
     * @param  Builder<static>  $query
     */
    public function scopePresent(Builder $query): void
    {
        $query->whereRaw(SwitchedOff::presentSql('persons'));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasOne<PersonIdentity, $this> */
    public function identity(): HasOne
    {
        return $this->hasOne(PersonIdentity::class, 'person_id');
    }

    /** @return HasMany<PersonAllergy, $this> */
    public function allergies(): HasMany
    {
        return $this->hasMany(PersonAllergy::class, 'person_id');
    }

    /** @return HasMany<PersonCondition, $this> */
    public function conditions(): HasMany
    {
        return $this->hasMany(PersonCondition::class, 'person_id');
    }

    /** @return HasMany<FamilyMember, $this> */
    public function familyMemberships(): HasMany
    {
        return $this->hasMany(FamilyMember::class, 'person_id');
    }

    /** @return HasMany<CaregiverLink, $this> */
    public function caregiverLinks(): HasMany
    {
        return $this->hasMany(CaregiverLink::class, 'person_id');
    }

    /** @return HasMany<AccessGrant, $this> */
    public function accessGrants(): HasMany
    {
        return $this->hasMany(AccessGrant::class, 'person_id');
    }

    /** @return HasMany<ConsentRecord, $this> */
    public function consentRecords(): HasMany
    {
        return $this->hasMany(ConsentRecord::class, 'person_id');
    }
}
