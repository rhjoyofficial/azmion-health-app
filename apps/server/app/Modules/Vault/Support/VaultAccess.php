<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Models\User;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\PrivacyFilter;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Models\VaultItem;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Who may do what in a person's vault on the patient side (plan-WP-18 decision 4). PersonGuard names the basis for
 * `vault_all`; VaultRight says what that basis may do. A no is always a 404, so a guessed id says nothing.
 *
 * The answer is about the record, not the permission key: the route asks `can:` for that, and both must say yes.
 * An Action that writes asks authorize() again after PersonRow::lock().
 */
final class VaultAccess
{
    /**
     * The one source of papers a caregiver and a family adult see. What a doctor or the system wrote needs more scopes than
     * `vault_all` (decision 24): a signed prescription asks for the scope `prescriptions`, and the rest is for the own side alone.
     */
    private const string OTHERS_SEE = 'upload';

    /** Where a value without a paper comes from when the patient's side typed it; a doctor's or a laboratory's is for the own side alone. */
    private const array TYPED = ['report', 'wellness'];

    public function __construct(
        private readonly PersonGuard $guard,
        private readonly PrivacyFilter $privacy,
    ) {}

    /** The basis that allows it, or null. Writes nothing into the audit context. */
    public function basis(User $viewer, string $personId, VaultRight $right): ?PersonBasis
    {
        $basis = $this->guard->basisOf($viewer, $personId, Scope::VaultAll);

        return $basis !== null && $right->isFor($basis) ? $basis : null;
    }

    /** The basis, or 404; a yes puts the role and the person acted for into the audit context. */
    public function authorize(User $viewer, string $personId, VaultRight $right): PersonBasis
    {
        if ($this->basis($viewer, $personId, $right) === null) {
            throw new NotFoundHttpException;
        }

        return $this->guard->authorize($viewer, $personId, Scope::VaultAll);
    }

    /** The same question about one item: a deleted one, and one hidden from the viewer, is not there. */
    public function itemBasis(User $viewer, VaultItem $item, VaultRight $right): ?PersonBasis
    {
        $basis = $item->status === 'active' ? $this->basis($viewer, $item->person_id, $right) : null;
        if ($basis !== null && $item->prescription_version_id !== null && ! $this->readsPrescriptions($viewer, $item->person_id)) {
            return null;
        }

        return $basis === null || ! self::showsSource($basis, $item) || $this->privacy->hides($viewer, $item->person_id, HiddenItemType::VaultItem->value, $item->id) ? null : $basis;
    }

    /**
     * The papers of this person the viewer may read, as a query: itemBasis() for VaultRight::Read in SQL (PaperSourceTest
     * holds the two together). Add conditions with where(); a choice goes into a where() of its own, because an orWhere()
     * on this query would stand beside the rule.
     *
     * @return Builder<VaultItem>
     */
    public function items(User $viewer, string $personId): Builder
    {
        $items = VaultItem::query()->where('vault_items.status', 'active');
        $basis = $this->basis($viewer, $personId, VaultRight::Read);
        if ($basis === null) {
            return $items->whereRaw('false');
        }
        if (! VaultRight::isOwnSide($basis)) {
            $items->where(fn (Builder $seen) => $seen->where(fn (Builder $papers) => $papers->where('vault_items.source', self::OTHERS_SEE)->whereNull('vault_items.prescription_version_id'))
                ->when($this->readsPrescriptions($viewer, $personId), fn (Builder $also) => $also->orWhereNotNull('vault_items.prescription_version_id')));
        }

        return $items->withoutHiddenFor($viewer, $personId);
    }

    /**
     * The values of this person the viewer may read (decision 20): whoever is not the own side does not see the value of a paper they may
     * not see, none of a paper that is gone, and without a paper only what the patient's side typed itself. Add conditions with where(), as with items().
     *
     * @return Builder<Observation>
     */
    public function values(User $viewer, string $personId): Builder
    {
        $values = Observation::query()->whereNull('observations.deleted_at');
        $basis = $this->basis($viewer, $personId, VaultRight::Read);
        if ($basis === null) {
            return $values->whereRaw('false');
        }
        if (! VaultRight::isOwnSide($basis)) {
            $values->where(fn (Builder $seen) => $seen->where(fn (Builder $typed) => $typed->whereNull('observations.vault_item_id')->whereIn('observations.source', self::TYPED))
                ->orWhereIn('observations.vault_item_id', $this->items($viewer, $personId)->select('vault_items.id')));
        }

        return $values->withoutHiddenFor($viewer, $personId);
    }

    public function seesValue(User $viewer, Observation $value): bool
    {
        return $this->values($viewer, $value->person_id)->whereKey($value->id)->exists();
    }

    private static function showsSource(PersonBasis $basis, VaultItem $item): bool
    {
        return VaultRight::isOwnSide($basis) || $item->source === self::OTHERS_SEE || $item->prescription_version_id !== null;
    }

    /** The paper of a signed prescription follows the scope `prescriptions` (plan-WP-17 decision 36); the own side has every scope. */
    private function readsPrescriptions(User $viewer, string $personId): bool
    {
        return $this->guard->basisOf($viewer, $personId, Scope::Prescriptions) !== null;
    }

    public function authorizeItem(User $viewer, VaultItem $item, VaultRight $right): PersonBasis
    {
        if ($this->itemBasis($viewer, $item, $right) === null) {
            throw new NotFoundHttpException;
        }

        return $this->authorize($viewer, $item->person_id, $right);
    }
}
