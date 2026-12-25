<?php

declare(strict_types=1);

use App\Modules\Vault\Actions\Uploads\OpenUpload;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\IndexPlan;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPapers;

/* The two questions OpenUpload asks before it opens (review of the uploads, finding 2), as the code really sends them. */

beforeEach(function (): void {
    VaultFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->actingAs($this->user);
});

/** The plan of the one query of OpenUpload that holds this piece. */
function cixPlan(string $piece): string
{
    $found = [];
    DB::listen(function (QueryExecuted $query) use ($piece, &$found): void {
        if (str_starts_with($query->sql, 'select') && str_contains($query->sql, $piece)) {
            $found[] = [$query->sql, $query->bindings];
        }
    });
    app(OpenUpload::class)->handle(test()->user, test()->person->id, 1, false, 1000);
    expect($found)->toHaveCount(1);

    return IndexPlan::of(...$found[0]);
}

it('adds up the bytes of one person from the index alone', function (): void {
    VaultPapers::rows($this->person->id, 500);
    foreach (range(1, 5) as $i) {
        VaultPapers::rows(PeopleFixtures::patient("Person {$i}")[1]->id, 300);
    }

    expect(cixPlan('sum("size_bytes")'))->toContain('Index Only Scan using files_vault_owner_size_index');
});

it('counts the open uploads of one person through an index of the person', function (): void {
    expect(cixPlan('count(*) as aggregate from "upload_sessions"'))->toMatch('/Index (Only )?Scan (using|on) upload_sessions_person_id_index/');
});

it('takes the index away and brings it back', function (): void {
    $migration = require database_path('migrations/2026_12_23_018001_index_vault_bytes_of_a_person.php');
    $index = fn (): ?string => DB::scalar("SELECT indexdef FROM pg_indexes WHERE indexname = 'files_vault_owner_size_index'");
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    $before = $index();

    $migration->down();
    $gone = $index();
    $migration->up();

    expect($before)->toContain('(owner_person_id) INCLUDE (size_bytes)')->toContain("'vault'")->toContain('deleted_at IS NULL')
        ->and($gone)->toBeNull()
        ->and($index())->toBe($before);
});
