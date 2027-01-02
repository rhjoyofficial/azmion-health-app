<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Accounts\AccessGrantFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Who may see what of a person (spec/02 access_grants, FR-ACC-10, FR-VLT-04, FR-DPT-02). grantee_id is a users.id
 * or a doctors.id depending on grantee_type, so it has no relation here; the Policy checks it.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property CarbonImmutable|null $valid_until
 * @property string|null $caregiver_link_id the link a caregiver_link grant belongs to (003030)
 */
#[UseFactory(AccessGrantFactory::class)]
final class AccessGrant extends Model
{
    /** @use HasFactory<AccessGrantFactory> */
    use HasFactory, ModuleRecord;

    /** For code outside Accounts that has to name the table and never asks it (AccessGrantsTest). */
    public const string TABLE = 'access_grants';

    protected $table = self::TABLE;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'valid_from' => 'immutable_datetime',
            'valid_until' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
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
    public function granter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }
}
