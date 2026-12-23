<?php

declare(strict_types=1);

namespace App\Core\Ids;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Auth;

/**
 * UUIDv7 key (spec/02 section 1, F1) that is also the public id, and route model binding that can only
 * find rows the signed-in user may reach (spec/03 principle 4, T08: a guessed or foreign id is 404, never 403).
 *
 * The model must say which rows a user may reach in scopeVisibleTo(). The same scope serves lists:
 * Model::query()->visibleTo($user). A public model says so on purpose by returning the query untouched.
 *
 * A UUIDv7 tells the millisecond it was made. A model whose id guests see, and whose time is nobody's business,
 * overrides newUniqueId() with a random UUID (Doctor does); never order such a model by id to get "newest".
 *
 * @mixin Model
 */
trait HasPublicUuid
{
    use HasUuids {
        HasUuids::resolveRouteBindingQuery as resolveUuidRouteBindingQuery;
    }

    /**
     * Narrow the query to the rows $user may reach ($user is null for a guest).
     *
     * @param  Builder<static>  $query
     */
    abstract public function scopeVisibleTo(Builder $query, ?User $user): void;

    /**
     * Every implicit binding of this model (and every scoped child binding) goes through here.
     *
     * @param  Model|Relation<*, *, *>|Builder<*>  $query
     * @param  mixed  $value
     * @param  string|null  $field
     * @return Builder<*>|Relation<*, *, *>
     */
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        $scoped = $query instanceof Model ? $query->newQuery() : $query;
        $builder = $scoped instanceof Relation ? $scoped->getQuery() : $scoped;

        $user = Auth::user();
        $user = $user instanceof User ? $user : null;

        // Grouped in brackets: an orWhere in the model's scope must never widen "id = ?" (the id lookup comes after).
        $builder->where(function (Builder $visible) use ($user): void {
            /** @var Builder<self> $visible */
            $this->scopeVisibleTo($visible, $user);
        });

        return $this->resolveUuidRouteBindingQuery($scoped, $value, $field);
    }
}
