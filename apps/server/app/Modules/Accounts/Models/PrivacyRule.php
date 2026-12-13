<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Accounts\PrivacyRuleFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An item a person hides inside the family (spec/02 privacy_rules, FR-ACC-10). hidden_from_user_id NULL = hidden from
 * every other family adult. item_id points at more than one table, so it has no relation here.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(PrivacyRuleFactory::class)]
final class PrivacyRule extends Model
{
    /** @use HasFactory<PrivacyRuleFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'privacy_rules';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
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
    public function hiddenFrom(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hidden_from_user_id');
    }
}
