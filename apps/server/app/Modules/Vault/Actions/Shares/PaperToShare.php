<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Shares;

use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\VaultProblem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Which papers of a person can go to a doctor (plan-WP-18 decisions 39 and 43): active, and not hidden from everyone. A prescription signed
 * here is not one of them: a doctor reads it as a prescription, and this row has no picture to show.
 */
final class PaperToShare
{
    /**
     * Holds the row of one paper until the transaction ends and gives its state, null when this person has no such paper. A share
     * and the end of the shares of a hidden paper both take it first, so whichever comes second sees the other. A write, not a
     * FOR UPDATE: only then does a second transaction above READ COMMITTED start again (PersonRow::lock()).
     */
    public static function lock(string $personId, string $itemId): ?string
    {
        $row = DB::selectOne('UPDATE vault_items SET updated_at = updated_at WHERE id = ? AND person_id = ? RETURNING status', [$itemId, $personId], useReadPdo: false);

        return $row === null ? null : (string) $row->status;
    }

    /** @throws VaultProblem item_gone or hidden_item: the paper cannot be shared as it is now. Inside a transaction. */
    public static function hold(string $personId, string $itemId, string $field = 'form'): void
    {
        if (self::lock($personId, $itemId) !== 'active') {
            throw new VaultProblem('item_gone', field: $field);
        }
        if (! self::of($personId)->whereKey($itemId)->exists()) {
            throw new VaultProblem('hidden_item', 409, $field);
        }
    }

    /** @return Builder<VaultItem> every paper of this person that can be shared */
    public static function of(string $personId): Builder
    {
        return VaultItem::query()->where('vault_items.person_id', $personId)->where('vault_items.status', 'active')->whereNull('vault_items.prescription_version_id')
            ->whereNotExists(fn (QueryBuilder $rule) => self::hiding($rule)->whereNull('hiding.hidden_from_user_id'));
    }

    /** The rules that hide a row of `vault_items`, as the inside of an EXISTS: PrivacyFilter answers for one person at a time. */
    public static function hiding(QueryBuilder $rule): QueryBuilder
    {
        return $rule->selectRaw('1')->from('privacy_rules as hiding')
            ->whereColumn('hiding.person_id', 'vault_items.person_id')
            ->where('hiding.item_type', 'vault_item')
            ->whereColumn('hiding.item_id', 'vault_items.id');
    }
}
