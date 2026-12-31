<?php

declare(strict_types=1);

namespace App\Modules\Perks\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Perks\BionicLinkFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A login linked to a Bionic shop customer (spec/02 bionic_links, FR-BNC-01). One live link per login and per shop
 * customer; the consent is a given bionic_link consent of the login's own person (database trigger).
 * consent_record_id points at Accounts: a uuid attribute (the Perks module never reads M02 to M07, decision 28).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $bionic_customer_id
 * @property string $consent_record_id
 * @property CarbonImmutable $linked_at
 * @property CarbonImmutable|null $unlinked_at
 * @property string $user_id
 */
#[UseFactory(BionicLinkFactory::class)]
final class BionicLink extends Model
{
    /** @use HasFactory<BionicLinkFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'bionic_links';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'linked_at' => 'immutable_datetime',
            'unlinked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<BionicCustomer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(BionicCustomer::class, 'bionic_customer_id');
    }
}
