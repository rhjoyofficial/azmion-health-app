<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Accounts\CaregiverLinkFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A caregiver invited for a person (spec/02 caregiver_links, FR-ACC-03, FR-ACC-04). What the caregiver may see is in
 * access_grants with the caregiver as grantee.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property CarbonImmutable|null $valid_until the optional end date (003020)
 */
#[UseFactory(CaregiverLinkFactory::class)]
final class CaregiverLink extends Model
{
    /** @use HasFactory<CaregiverLinkFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'caregiver_links';

    protected $guarded = [];

    protected $hidden = ['invite_code_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'accepted_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            // plan-WP-08 decision 21: the optional end date of the link.
            'valid_until' => 'immutable_datetime',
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
    public function caregiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'caregiver_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }
}
