<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Auth\Contracts\ConsultAccessResolver;
use App\Core\Auth\Contracts\EmergencyAccessResolver;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PrivacyRule;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What a person hid, for every module that shows items of a person (plan-WP-08 decision 18, RL-02, RL-14). A list uses the
 * query scope, one item asks hides(); hiddenIds() is for a caller that holds the ids already. All three ask the same
 * question: the person and the family managers see everything (markedIds() names what is hidden from somebody), anybody
 * else misses what is hidden from everyone or from them.
 *
 * A hidden consult hides its prescriptions and their papers in the records too, and every other paper that was sent in the call, in every one of
 * these answers (PaperOfPrescription).
 *
 * It fails closed: an unknown item type or table, a person who is not there (erased, removed) or a viewer PersonAccess
 * knows no basis for gets nothing. It takes items away and never gives access: which scope the viewer needs is asked
 * by the item's own Policy, as before.
 *
 * Call the scope LAST among the conditions: it holds against every OR before it, but an orWhere() written after it on the
 * same query stands beside the filter and lets rows past it. Put such a choice before it, or in a where() of its own.
 *
 * The doctor of a consult (RL-01 a) has no basis in PersonAccess: Core's ConsultAccessResolver answers for them, and they see everything
 * but the hidden items. It is asked only when PersonAccess says no. The doctor with an open emergency
 * access is answered the same way by EmergencyAccessResolver (plan-WP-19 decision 22): what is hidden stays hidden in an emergency too.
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
        $seesAll = $this->seesAll($viewer, $personId);
        if ($type === null || $seesAll === null) {
            throw new NotFoundHttpException;
        }

        return $seesAll ? [] : self::ids($type, $personId, $viewer->id);
    }

    /**
     * What the person hides from the doctor of a consult, who has no basis here: the caller has asked first whether this doctor may read
     * the person at all (ConsultAccessResolver, or the consult itself).
     *
     * @return list<string>
     */
    public function hiddenFromDoctor(string $doctorUserId, string $personId, HiddenItemType $type): array
    {
        return self::ids($type, $personId, $doctorUserId);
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
     * hides() for many at once, in one statement beside the facts of PersonAccess: for each entry of the list its answer.
     *
     * @param  list<array{0: User, 1: string, 2: string}>  $asked  viewer, person id and item id
     * @return list<bool>
     */
    public function hidesMany(array $asked, string $itemType): array
    {
        $type = HiddenItemType::tryFrom($itemType);
        $this->access->readAhead(array_map(fn (array $one): array => [$one[0]->id, $one[1]], $asked));
        $hidden = [];
        $ids = array_values(array_unique(array_map(strtolower(...), array_column($asked, 2))));
        $with = $type === null ? [] : PaperOfPrescription::hiddenWith($type, $ids);
        $kinds = $type === null ? [] : [$type->value, ...($with === [] ? [] : [HiddenItemType::Prescription->value, HiddenItemType::Consult->value])];
        foreach ($kinds === [] || $ids === [] ? [] : PrivacyRule::query()->whereIn('item_type', $kinds)->whereIn('person_id', array_unique(array_column($asked, 1)))
            ->whereIn('item_id', array_values(array_unique([...$ids, ...array_merge(...array_map(array_values(...), array_values($with)))])))->toBase()->get(['person_id', 'item_type', 'item_id', 'hidden_from_user_id']) as $rule) {
            $hidden[$rule->person_id.'|'.$rule->item_type.'|'.$rule->item_id.'|'.($rule->hidden_from_user_id ?? 'everybody')] = true;
        }

        return array_map(function (array $one) use ($type, $hidden, $with): bool {
            [$viewer, $personId, $itemId] = $one;
            $seesAll = $this->seesAll($viewer, $personId);
            $person = strtolower($personId);
            $rules = $type === null ? [] : [$type->value => strtolower($itemId), ...$with[strtolower($itemId)] ?? []];
            $isHidden = array_any($rules, static fn (string $id, string $kind): bool => isset($hidden["{$person}|{$kind}|{$id}|everybody"]) || isset($hidden["{$person}|{$kind}|{$id}|{$viewer->id}"]));

            return $type === null || $seesAll === null || (! $seesAll && $isHidden);
        }, $asked);
    }

    /**
     * The items somebody cannot see, for the mark beside them: only the person and the family managers learn it.
     *
     * @return list<string>
     */
    public function markedIds(User $viewer, string $personId, string $itemType): array
    {
        $type = HiddenItemType::tryFrom($itemType);

        return $type === null || $this->seesAll($viewer, $personId) !== true ? [] : self::ids($type, $personId);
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
        $seesAll = $this->seesAll($viewer, $personId);
        if ($type === null || $seesAll === null) {
            return $items->whereRaw('false');
        }
        $items->where("{$table}.person_id", $personId);

        if ($seesAll) {
            return $items;
        }
        if ($type === HiddenItemType::VaultItem || $type === HiddenItemType::Prescription) {
            $items->whereNotExists(fn (QueryBuilder $rule) => ($type === HiddenItemType::VaultItem ? PaperOfPrescription::rulesOfRow($rule) : PaperOfPrescription::rulesOfConsult($rule))
                ->where(fn (QueryBuilder $whom) => $whom->whereNull('rule.hidden_from_user_id')->orWhere('rule.hidden_from_user_id', $viewer->id)));
        }

        return $items->whereNotExists(fn (QueryBuilder $rule) => $rule->selectRaw('1')->from('privacy_rules')
            ->whereColumn('privacy_rules.person_id', "{$table}.person_id")->where('privacy_rules.item_type', $type->value)
            ->whereColumn('privacy_rules.item_id', "{$table}.id")
            ->where(fn (QueryBuilder $whom) => $whom->whereNull('privacy_rules.hidden_from_user_id')->orWhere('privacy_rules.hidden_from_user_id', $viewer->id)));
    }

    /**
     * True: also what is hidden (the person and the family managers). False: all but the hidden items. Null: nothing at all.
     *
     * The question about the consult goes through the container, not the constructor: whoever answers it uses this filter itself.
     */
    private function seesAll(User $viewer, string $personId): ?bool
    {
        $basis = $this->access->anyBasis($viewer, $personId);
        if ($basis !== null) {
            return $basis === PersonBasis::Own || $basis === PersonBasis::FamilyManager;
        }

        $container = Container::getInstance();

        return Str::isUuid($personId)
            && ($container->make(ConsultAccessResolver::class)->hasConsultWith($viewer, $personId) || $container->make(EmergencyAccessResolver::class)->hasOpenWindow($viewer, $personId))
            && Person::query()->open()->whereKey($personId)->exists() ? false : null;
    }

    /** @return Builder<PrivacyRule> */
    private static function rules(HiddenItemType $type): Builder
    {
        return PrivacyRule::query()->where('item_type', $type->value);
    }

    /**
     * @param  string|null  $fromUserId  hidden from everyone or from this one; null: from anybody
     * @return list<string>
     */
    private static function ids(HiddenItemType $type, string $personId, ?string $fromUserId = null): array
    {
        $whom = static fn (string $column) => static fn ($rule) => $fromUserId === null ? $rule : $rule->whereNull($column)->orWhere($column, $fromUserId);
        $ids = self::rules($type)->where('person_id', $personId)->where($whom('hidden_from_user_id'))->distinct()->orderBy('item_id')->pluck('item_id')->map(strval(...))->all();
        if ($type === HiddenItemType::Prescription) {
            $ids = [...$ids, ...PaperOfPrescription::ofHiddenConsults($personId)->where($whom('rule.hidden_from_user_id'))->pluck('rx.id')->map(strval(...))->all()];
        }
        if ($type === HiddenItemType::VaultItem) {
            $ids = [...$ids, ...PaperOfPrescription::withRule($personId)->where($whom('rule.hidden_from_user_id'))->pluck('paper.id')->map(strval(...))->all()];
        }

        return array_values(array_unique($ids));
    }
}
