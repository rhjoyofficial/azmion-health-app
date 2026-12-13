<?php

declare(strict_types=1);

namespace Tests\Fixtures\Core;

use App\Core\Ids\HasPublicUuid;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Test-only record for HasPublicUuid and BasePolicy. The visibility scope uses a bare orWhere on purpose:
 * the binding must still put it in brackets.
 *
 * @property string $id
 * @property string $owner_id
 * @property string $person_id
 * @property bool $is_public
 */
final class KitNote extends Model
{
    use HasPublicUuid;

    protected $table = 'kit_notes';

    protected $guarded = [];

    protected $casts = ['is_public' => 'boolean'];

    /** @param Builder<static> $query */
    public function scopeVisibleTo(Builder $query, ?User $user): void
    {
        if ($user === null) {
            $query->whereRaw('false');

            return;
        }

        $query->where('owner_id', $user->id)->orWhere('is_public', true);
    }

    public static function createTable(): void
    {
        Schema::create('kit_notes', function ($table): void {
            $table->uuid('id')->primary();
            $table->uuid('owner_id');
            $table->uuid('person_id');
            $table->boolean('is_public')->default(false);
            $table->timestampsTz();
        });
    }
}
