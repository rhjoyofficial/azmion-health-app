<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Core\Database\Casts\Bytea;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Accounts\PersonIdentityFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * National id and address of a person, kept apart so it can be mirrored in-country alone (spec/02 person_identities,
 * restricted class R4). The NID is encrypted; nid_hash is its blind index (BlindIndex::NID) for duplicate checks.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(PersonIdentityFactory::class)]
final class PersonIdentity extends Model
{
    /** @use HasFactory<PersonIdentityFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'person_identities';

    protected $guarded = [];

    protected $hidden = ['nid_number_enc', 'nid_hash', 'address_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'nid_number_enc' => 'encrypted',
            'nid_hash' => Bytea::class,
            'address_enc' => 'encrypted',
            'verified_at' => 'immutable_datetime',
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
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
