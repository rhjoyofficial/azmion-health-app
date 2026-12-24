<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Models\User;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\PrivacyFilter;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Vault\Models\VaultItem;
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

        return $basis === null || $this->privacy->hides($viewer, $item->person_id, HiddenItemType::VaultItem->value, $item->id) ? null : $basis;
    }

    public function authorizeItem(User $viewer, VaultItem $item, VaultRight $right): PersonBasis
    {
        if ($this->itemBasis($viewer, $item, $right) === null) {
            throw new NotFoundHttpException;
        }

        return $this->authorize($viewer, $item->person_id, $right);
    }
}
