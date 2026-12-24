<?php

declare(strict_types=1);

use App\Modules\Vault\Jobs\ExpireUploadSessionsJob;
use App\Modules\Vault\Jobs\PurgeDeletedVaultFilesJob;
use App\Modules\Vault\Jobs\SweepVaultFilesJob;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\IndexPlan;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPapers;

/*
 * Every query of group A as the code really sends it, and the index that serves it (plan-WP-18, "Each real query uses an
 * index"). The queries are caught while a page opens or a job runs, so a changed query is a changed test.
 */

beforeEach(function (): void {
    $this->withoutVite(); // the page files come with the page group
    $this->clock = VaultFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
});

/** The plan of the one query that $work sends and that holds all these pieces. @param list<string> $pieces */
function iixPlan(Closure $work, array $pieces): string
{
    $found = [];
    $listening = true;
    DB::listen(function (QueryExecuted $query) use ($pieces, &$found, &$listening): void {
        if ($listening && array_filter($pieces, fn (string $piece): bool => ! str_contains($query->sql, $piece)) === []) {
            $found[$query->sql] = $query->bindings;
        }
    });
    $work();
    $listening = false;
    expect(array_keys($found))->toHaveCount(1);

    // Without the quotes: IndexPlan refreshes the statistics of the tables it can read in the query.
    return IndexPlan::of(str_replace('"', '', (string) array_key_first($found)), array_values($found)[0]);
}

it('reads the list, filtered or searched, from the index of the list', function (string $query, ?string $word): void {
    VaultPapers::paper($this->person, 1, ['title' => 'Blood test', 'occurred_on' => '2027-01-05']);
    PeopleFixtures::web($this->user);

    $plan = iixPlan(fn () => $this->withHeaders($word === null ? [] : ['X-Dorodi-Search' => $word])->get("/app/people/{$this->person->id}/vault{$query}")->assertOk(),
        ['select * from "vault_items"', 'order by "vault_items"."occurred_on" desc']);

    expect($plan)->toContain('vault_items_person_list_index')->toContain('Presorted Key: occurred_on')->not->toMatch('/(^|->)\s*Sort\s+\(/m');
})->with(['whole' => ['', null], 'filtered' => ['?filter[kind]=report&filter[from]=2027-01-01&filter[to]=2027-01-31', null], 'searched' => ['', 'blood']]);

it('counts the pages of a list from the index of the pages', function (): void {
    VaultPapers::paper($this->person, 2);
    PeopleFixtures::web($this->user);

    expect(iixPlan(fn () => PeopleFixtures::visit("/app/people/{$this->person->id}/vault")->assertOk(), ['from "vault_item_pages"', 'count(*)']))->toContain('vault_item_pages_item_index');
});

it('reads the timeline from its index', function (): void {
    VaultPapers::paper($this->person);
    PeopleFixtures::web($this->user);

    expect(iixPlan(fn () => PeopleFixtures::visit("/app/people/{$this->person->id}/vault/timeline")->assertOk(), ['from "timeline_entries"']))
        ->toContain('timeline_entries_person_page_index')->not->toMatch('/(^|->)\s*Sort\s+\(/m');
});

it('finds the same first page through the index of the content', function (): void {
    $item = VaultPapers::paper($this->person);
    // Enough files of this person that reading them all costs more than asking for the content.
    VaultPapers::rows($this->person->id, 500, $this->clock->now());
    PeopleFixtures::web($this->user);

    expect(iixPlan(fn () => PeopleFixtures::visit("/app/people/{$this->person->id}/vault/items/{$item->id}")->assertOk(), ['from "files"', 'sha256 = decode']))->toContain('files_sha256');
});

it('finds uploads whose day is over through the index of the expiry', function (): void {
    VaultPapers::upload($this->user, $this->person);

    expect(iixPlan(fn () => app()->call([new ExpireUploadSessionsJob, 'handle']), ['expires_at <=']))->toContain('upload_sessions_expiry_index');
});

it('finds ended uploads that still hold files without reading the saved ones', function (): void {
    VaultPapers::upload($this->user, $this->person, [1], ['status' => 'abandoned']);
    // 500 saved ones, which must cost the job nothing.
    $item = VaultPapers::paper($this->person);
    DB::insert('INSERT INTO vault_items (id, person_id, kind, title, source, status, file_id, occurred_on, uploaded_by)
        SELECT uuidv7(), person_id, kind, title, source, status, file_id, occurred_on, uploaded_by FROM vault_items, generate_series(1, 500) WHERE id = ?', [$item->id]);
    DB::insert("INSERT INTO upload_sessions (id, user_id, person_id, status, page_count, from_pdf, original_size_bytes, target_bytes, expires_at, vault_item_id)
        SELECT uuidv7(), ?, person_id, 'confirmed', 1, false, 1, 1048576, created_at, id FROM vault_items WHERE id <> ?", [$this->user->id, $item->id]);

    expect(iixPlan(fn () => app()->call([new ExpireUploadSessionsJob, 'handle']), ['from "upload_sessions"', '"upload_sessions"."vault_item_id" is null', 'exists']))
        ->toContain('upload_sessions_vault_item_id_unique');
});

it('finds deleted papers through the index of the purge, the oldest first', function (): void {
    VaultPapers::paper($this->person, 1, ['status' => 'deleted', 'deleted_at' => $this->clock->now()]);

    expect(iixPlan(fn () => app()->call([new PurgeDeletedVaultFilesJob, 'handle']), ['"vault_items"."purged_at" is null', 'order by "vault_items"."deleted_at"']))->toContain('vault_items_purge_index');
});

it('walks the files of the sweep by their key', function (): void {
    VaultPapers::row($this->person->id, $this->clock->now()->subDays(2));

    expect(iixPlan(fn () => app()->call([new SweepVaultFilesJob, 'handle']), ['from "files"', 'object_key LIKE']))->toContain('files_pkey');
});
