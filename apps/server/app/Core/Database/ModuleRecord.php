<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Ids\HasPublicUuid;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * What every module model shares (plan-WP-03 decision 8), so no model copies it:
 * - the UUIDv7 key that is also the public id, with scoped route binding (HasPublicUuid);
 * - times written with microseconds (every column is timestamptz(6); Laravel's default format drops them);
 * - visibility denied by default: until the module's Policy work package (WP-07 onward) overrides
 *   scopeVisibleTo(), no route binding and no visibleTo() list can reach a row (FR-FND-01, deny by default).
 *
 * @mixin Model
 */
trait ModuleRecord
{
    use HasPublicUuid;

    public function getDateFormat(): string
    {
        return 'Y-m-d H:i:s.uP';
    }

    /**
     * Deny by default. A module overrides this in its model when its Policy work package lands.
     *
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, ?User $user): void
    {
        $query->whereRaw('false');
    }
}
