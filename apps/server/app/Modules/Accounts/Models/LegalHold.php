<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Accounts\LegalHoldFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A legal hold on a person or on one consult (plan-WP-08 decision 34, migration 003070): while it is live
 * (released_at NULL) no destruction path may remove that person's data. Released once, never deleted (trigger).
 * Plain model: Support\LegalHolds reads it, the Actions PlaceLegalHold and ReleaseLegalHold write it.
 *
 * @property string $id
 * @property string|null $person_id
 * @property string|null $consult_id
 * @property string $reason
 * @property string $placed_by
 * @property CarbonImmutable $placed_at
 * @property string|null $released_by
 * @property CarbonImmutable|null $released_at
 * @property string|null $release_reason
 */
#[UseFactory(LegalHoldFactory::class)]
final class LegalHold extends Model
{
    /** @use HasFactory<LegalHoldFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'legal_holds';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'placed_at' => 'immutable_datetime',
            'released_at' => 'immutable_datetime',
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
    public function placer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'placed_by');
    }

    /** @return BelongsTo<User, $this> */
    public function releaser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }
}
