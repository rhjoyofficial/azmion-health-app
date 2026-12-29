<?php

declare(strict_types=1);

use App\Modules\Vault\Models\TimelineEntry;
use App\Modules\Vault\Support\VaultAccess;
use Illuminate\Database\Eloquent\Builder;
use Tests\Support\IndexPlan;
use Tests\Support\VaultFixtures;

/*
 * The two fixed orders of the vault, newest first with the id as the second key, are read from an index (plan-WP-18 decisions
 * 21 and 24): the papers by the day of the paper, the timeline by its moment. The index gives the first key in order; only rows
 * of the same day or moment are sorted by id (an Incremental Sort), never the whole vault.
 */

beforeEach(function (): void {
    VaultFixtures::boot();
    [$this->viewer, $this->person] = VaultFixtures::visitor('caregiver with vault_all');
    VaultFixtures::item($this->person);
});

function lotPlan(Builder $query): string
{
    return IndexPlan::of($query->limit(21)->toSql(), $query->getBindings());
}

it('reads a page of papers from the index of the list', function (bool $nextPage): void {
    $query = app(VaultAccess::class)->items($this->viewer, $this->person->id)->orderByDesc('occurred_on')->orderByDesc('vault_items.id');
    if ($nextPage) {
        $query->whereRowValues(['vault_items.occurred_on', 'vault_items.id'], '<', ['2027-01-10', $this->person->id]);
    }

    expect($plan = lotPlan($query))->toContain('vault_items_person_list_index')
        ->and($plan)->toContain('Presorted Key: vault_items.occurred_on')
        ->and($plan)->not->toMatch('/(^|->)\s*Sort\s+\(/m');
})->with(['first page' => [false], 'next page' => [true]]);

it('reads a page of the timeline from its index', function (): void {
    $query = TimelineEntry::query()->where('person_id', $this->person->id)->orderByDesc('occurred_at')->orderByDesc('id')
        ->whereRowValues(['occurred_at', 'id'], '<', ['2027-01-10 00:00:00+00', $this->person->id]);

    expect($plan = lotPlan($query))->toContain('timeline_entries_person_page_index')
        ->and($plan)->toContain('Presorted Key: occurred_at')
        ->and($plan)->not->toMatch('/(^|->)\s*Sort\s+\(/m');
});
