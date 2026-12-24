<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Models\User;
use App\Modules\Accounts\Models\PrivacyRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What a person hid, for every module that shows items of a person (plan-WP-08 decision 18, RL-02, RL-14). A list uses the
 * query scope, one item asks hides(); hiddenIds() is for a caller that holds the ids already. All three ask the same
 * question: the person and the family managers see everything (markedIds() names what is hidden from somebody), anybody
 * else misses what is hidden from everyone or from them.
 *
 * It fails closed: an unknown item type or table, a person who is not there (erased, removed) or a viewer PersonAccess
 * knows no basis for gets nothing. It takes items away and never gives access: which scope the viewer needs is asked
 * by the item's own Policy, as before.
 *
 * Call the scope LAST among the conditions: it holds against every OR before it, but an orWhere() written after it on the
 * same query stands beside the filter and lets rows past it. Put such a choice before it, or in a where() of its own.
 *
 * A doctor in a consult has no basis here yet, so every list is empty for them. That is not "no reports", and the way out
 * is never to leave the filter out: WP-16 adds the consult basis to PersonAccess::anyBasis(), and the filter then shows the
 * doctor everything but the hidden items.
 *
 *   Prescription::query()->withoutHiddenFor($viewer, $personId)->orderByDesc('issued_at')
 */
final class PrivacyFilter
{
    public function __construct(private readonly PersonAccess $access) {}

    /**
     * Registers the query scope, the only door to apply(): run as an Eloquent scope, what the query asked before is put in
     * brackets first, so `a OR b` cannot carry a row past the filter.
     */
    public static function registerScope(): void
    {
        $filter = fn (Builder $items, User $viewer, string $personId): Builder => app(self::class)->apply($items, $viewer, $personId);

        Builder::macro('withoutHiddenFor', function (User $viewer, string $personId) use ($filter): Builder {
            /** @var Builder<Model> $this */
            return $this->callScope($filter, [$viewer, $personId]);
        });
    }

    /**
     * The items of this type the viewer may not see.
     *
     * @return list<string>
     *
     * @throws NotFoundHttpException when nothing may be shown at all: no list of ids can say "every item"
     */
    public function hiddenIds(User $viewer, string $personId, string $itemType): array
    {
        $type = HiddenItemType::tryFrom($itemType);
        $basis = $this->access->anyBasis($viewer, $personId);
        if ($type === null || $basis === null) {
            throw new NotFoundHttpException;
        }

        return self::seesAll($basis) ? [] : self::ids(self::rules($type)->where('person_id', $personId)
            ->where(fn (Builder $rule) => $rule->whereNull('hidden_from_user_id')->orWhere('hidden_from_user_id', $viewer->id)));
    }

    /** Whether one item must be left out for this viewer; yes when it cannot be told. */
    public function hides(User $viewer, string $personId, string $itemType, string $itemId): bool
    {
        try {
            return in_array(strtolower($itemId), $this->hiddenIds($viewer, $personId, $itemType), true);
        } catch (NotFoundHttpException) {
            return true;
        }
    }

    /**
     * The items somebody cannot see, for the mark beside them: only the person and the family managers learn it.
     *
     * @return list<string>
     */
    public function markedIds(User $viewer, string $personId, string $itemType): array
    {
        $type = HiddenItemType::tryFrom($itemType);
        $basis = $this->access->anyBasis($viewer, $personId);

        return $type === null || $basis === null || ! self::seesAll($basis) ? [] : self::ids(self::rules($type)->where('person_id', $personId));
    }

    /**
     * `->withoutHiddenFor($viewer, $personId)` on a query of items: the rows of this person the viewer may see, filtered in
     * SQL. The item type is the query's own table, so a caller cannot name the wrong one. Private: see registerScope().
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $items
     * @return Builder<TModel>
     */
    private function apply(Builder $items, User $viewer, string $personId): Builder
    {
        $table = $items->getModel()->getTable();
        $type = HiddenItemType::ofTable($table);
        $basis = $this->access->anyBasis($viewer, $personId);
        if ($type === null || $basis === null) {
            return $items->whereRaw('false');
        }
        $items->where("{$table}.person_id", $personId);

        return self::seesAll($basis) ? $items : $items->whereNotExists(fn (QueryBuilder $rule) => $rule->selectRaw('1')->from('privacy_rules')
            ->whereColumn('privacy_rules.person_id', "{$table}.person_id")->where('privacy_rules.item_type', $type->value)
            ->whereColumn('privacy_rules.item_id', "{$table}.id")
            ->where(fn (QueryBuilder $whom) => $whom->whereNull('privacy_rules.hidden_from_user_id')->orWhere('privacy_rules.hidden_from_user_id', $viewer->id)));
    }

    private static function seesAll(PersonBasis $basis): bool
    {
        return $basis === PersonBasis::Own || $basis === PersonBasis::FamilyManager;
    }

    /** @return Builder<PrivacyRule> */
    private static function rules(HiddenItemType $type): Builder
    {
        return PrivacyRule::query()->where('item_type', $type->value);
    }

    /**
     * @param  Builder<PrivacyRule>  $rules
     * @return list<string>
     */
    private static function ids(Builder $rules): array
    {
        return array_values($rules->distinct()->orderBy('item_id')->pluck('item_id')->map(strval(...))->all());
    }
}
