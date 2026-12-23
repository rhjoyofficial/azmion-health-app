<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Accounts\FamilyMemberFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person's membership of a family (spec/02 family_members). The database refuses a change that leaves a group
 * with active dependants and no active adult or holder (last-adult rule, G12).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property CarbonImmutable $joined_at
 * @property CarbonImmutable|null $left_at NULL while the person is in the family
 */
#[UseFactory(FamilyMemberFactory::class)]
final class FamilyMember extends Model
{
    /** @use HasFactory<FamilyMemberFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'family_members';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'can_manage_dependants' => 'boolean',
            'joined_at' => 'immutable_datetime',
            'left_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<FamilyGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(FamilyGroup::class, 'family_group_id');
    }

    /** @return BelongsTo<Person, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'person_id');
    }
}
