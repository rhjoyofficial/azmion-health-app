<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Items;

use App\Core\Http\ETag;
use App\Models\User;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\PersonRow;
use App\Modules\Vault\Support\VaultAccess;
use App\Modules\Vault\Support\VaultProblem;
use App\Modules\Vault\Support\VaultRight;

/**
 * The first step of Edit and Delete (plan-WP-18 decisions 18, 19 and 28): the locks, the right, and the version of the page the
 * person was looking at. Call it in the transaction that writes.
 */
final class LockVaultItem
{
    public function __construct(
        private readonly PersonRow $people,
        private readonly VaultAccess $access,
    ) {}

    /** The paper as it is under the lock. */
    public function handle(User $actor, string $personId, string $itemId, ?string $version): VaultItem
    {
        $this->people->lock($personId);
        $item = VaultItem::query()->where('person_id', $personId)->findOrFail($itemId);
        $this->access->authorizeItem($actor, $item, VaultRight::Change);
        // Before the version: "look at it again" would send the person round in a circle.
        if ($item->source !== 'upload') {
            throw new VaultProblem('clinical_document', 409);
        }
        ETag::check('vault_items', $item->id, $version);

        return $item->refresh();
    }
}
