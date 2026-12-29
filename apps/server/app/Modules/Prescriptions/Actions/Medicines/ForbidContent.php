<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions\Medicines;

use App\Modules\Prescriptions\Models\Ingredient;
use App\Modules\Prescriptions\Support\RxProblem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StillSignedIn;

/**
 * Puts a content on the list "never by telemedicine" (plan-WP-17 decision 10): one clinician, at once. Every content that holds its name,
 * itself or by another name, goes along and goes first, so no salt of it is free for a moment. Rows are taken in the order of their id, the
 * same order in which a signature reads them.
 */
final class ForbidContent
{
    public function __construct(private readonly StillSignedIn $signedIn, private readonly AuditLogger $audit) {}

    /** @return list<Ingredient> what would go along; the page shows it before the tap */
    public function goesAlong(string $ingredientId): array
    {
        $found = [$ingredientId => true];
        $next = [$ingredientId];
        while ($next !== []) {
            $next = array_values(array_filter($this->holdersOf($next), static fn (string $id): bool => ! isset($found[$id])));
            $found += array_fill_keys($next, true);
        }
        unset($found[$ingredientId]);

        return array_values(Ingredient::query()->whereKey(array_keys($found))->orderBy('name')->get()->all());
    }

    /**
     * @param  string  $source  where it stands: the gazette, a letter
     * @return list<string> the names that are forbidden now
     */
    public function handle(User $by, string $ingredientId, string $source, string $reason): array
    {
        return DB::transaction(function () use ($by, $ingredientId, $source, $reason): array {
            $this->signedIn->assert($by->id);
            // The same word the guard of the database takes: nobody adds a name meanwhile.
            DB::statement("SELECT pg_advisory_xact_lock(hashtext('ingredient_words'))");
            $rows = collect([...$this->goesAlong($ingredientId), Ingredient::query()->findOrFail($ingredientId)]);
            foreach ($rows->pluck('id')->sort() as $id) {
                DB::update('UPDATE ingredients SET updated_at = updated_at WHERE id = ?', [$id]);
            }
            $names = [];
            $waiting = $rows->map(static fn (Ingredient $one): Ingredient => $one->refresh())->reject(static fn (Ingredient $one): bool => $one->never_remote);
            // The one that nobody free holds any more comes next; the name itself comes last.
            while ($waiting->isNotEmpty()) {
                $next = $waiting->first(fn (Ingredient $one): bool => array_diff(array_intersect($this->holdersOf([$one->id]), $waiting->pluck('id')->all()), [$one->id]) === [])
                    ?? throw new RxProblem('contents_hold_each_other');
                $next->update(['never_remote' => true, 'never_remote_source' => $source]);
                $this->audit->audit('content.forbidden', $next, ['never_remote' => false], ['never_remote' => true, 'name' => $next->name, 'source' => $source], $reason);
                $names[] = $next->name;
                $waiting = $waiting->reject(static fn (Ingredient $one): bool => $one->id === $next->id);
            }

            return $names;
        }, 5);
    }

    /**
     * Free contents that hold a name of these, by their own name or another one.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function holdersOf(array $ids): array
    {
        $marks = implode(',', array_fill(0, count($ids), '?'));

        return array_column(DB::select(<<<SQL
            SELECT DISTINCT i.id FROM ingredients i LEFT JOIN ingredient_names o ON o.ingredient_id = i.id
            JOIN (SELECT name FROM ingredients WHERE id IN ({$marks}) UNION SELECT name FROM ingredient_names WHERE ingredient_id IN ({$marks})) w
                ON rx_holds(i.name, w.name) OR rx_holds(o.name, w.name)
            WHERE NOT i.never_remote AND i.id NOT IN ({$marks})
            SQL, [...$ids, ...$ids, ...$ids]), 'id');
    }
}
