<?php

declare(strict_types=1);

use App\Modules\Vault\Models\VaultItem;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\IndexPlan;

/*
 * The helper of the index tests refreshes the statistics of every table a query reads: hand-written SQL names it bare, Eloquent
 * writes it in quotes. A table it misses keeps what earlier tests left, and the plan then depends on their order.
 */

/** @param list<mixed> $bindings @return list<string> the tables the helper analyzed for this query */
function indexPlanAnalyzed(string $sql, array $bindings = []): array
{
    $tables = [];
    DB::listen(function (QueryExecuted $query) use (&$tables): void {
        if (str_starts_with($query->sql, 'ANALYZE ')) {
            $tables[] = str_replace('"', '', substr($query->sql, 8));
        }
    });
    IndexPlan::of($sql, $bindings);
    sort($tables);

    return $tables;
}

it('refreshes the statistics of every table, with and without quotes', function (string $sql, array $tables): void {
    expect(indexPlanAnalyzed($sql))->toBe($tables);
})->with([
    'as written by hand' => ['SELECT 1 FROM vault_items i JOIN persons p ON p.id = i.person_id', ['persons', 'vault_items']],
    'in quotes' => ['select 1 from "vault_items" inner join "persons" as "p" on "p"."id" = "vault_items"."person_id"', ['persons', 'vault_items']],
    'one table twice' => ['select 1 from "persons" join persons p on p.id = "persons"."id"', ['persons']],
    'a name of the query itself is no table' => ['WITH own AS (SELECT id FROM "persons") SELECT 1 FROM own', ['persons']],
]);

it('refreshes the tables of a query of Eloquent, also inside an EXISTS', function (): void {
    $query = VaultItem::query()->whereExists(fn ($exists) => $exists->selectRaw('1')->from('privacy_rules as hiding')->whereColumn('hiding.item_id', 'vault_items.id'));

    expect(indexPlanAnalyzed($query->toSql(), $query->getBindings()))->toBe(['privacy_rules', 'vault_items']);
});
