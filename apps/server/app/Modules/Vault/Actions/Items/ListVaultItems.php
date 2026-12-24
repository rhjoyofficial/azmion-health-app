<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Items;

use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Models\User;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Models\VaultItemPage;
use App\Modules\Vault\Support\SearchWord;
use App\Modules\Vault\Support\VaultAccess;
use App\Modules\Vault\Support\VaultItemKind;
use App\Modules\Vault\Support\VaultListQuery;
use Illuminate\Database\Eloquent\Builder;

/** The papers of a person this reader may see, the newest day first (plan-WP-18 decision 21). */
final class ListVaultItems
{
    public function __construct(private readonly VaultAccess $access) {}

    /** @return Paginated<array{item: VaultItem, pages: int}> */
    public function handle(User $viewer, string $personId, ListQuery $query, ?string $word = null): Paginated
    {
        $items = $this->access->items($viewer, $personId);
        if ($word !== null) {
            $items->where('vault_items.title', 'ilike', SearchWord::pattern($word));
        }
        $page = $query->defaultSort('-occurred_on')->filters([
            'kind' => fn (Builder $rows, string $kind) => $rows->where('vault_items.kind', self::kind($kind)),
            'from' => fn (Builder $rows, string $day) => $rows->where('vault_items.occurred_on', '>=', VaultListQuery::day('from', $day)),
            'to' => fn (Builder $rows, string $day) => $rows->where('vault_items.occurred_on', '<=', VaultListQuery::day('to', $day)),
        ])->cursor($items);
        $counts = self::pageCounts(array_map(fn (VaultItem $item): string => $item->id, $page->data));

        return $page->through(fn (VaultItem $item): array => ['item' => $item, 'pages' => $counts[$item->id] ?? 0]);
    }

    /**
     * One query for the whole list.
     *
     * @param  list<string>  $itemIds
     * @return array<string, int>
     */
    private static function pageCounts(array $itemIds): array
    {
        $counts = [];
        $rows = VaultItemPage::query()->toBase()->whereIn('vault_item_id', $itemIds)->groupBy('vault_item_id')->selectRaw('vault_item_id, count(*) AS pages')->pluck('pages', 'vault_item_id');
        foreach ($rows as $itemId => $pages) {
            $counts[(string) $itemId] = (int) $pages;
        }

        return $counts;
    }

    private static function kind(string $value): string
    {
        $kind = VaultItemKind::tryFrom($value);

        return $kind !== null && in_array($kind, VaultItemKind::choices(), true) ? $kind->value : throw InvalidListQuery::filter('kind', 'This is not a kind of paper.');
    }
}
