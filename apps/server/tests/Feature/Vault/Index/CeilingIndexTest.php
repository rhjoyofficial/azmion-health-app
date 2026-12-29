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
    // A test's rows were never vacuumed, so an index-only scan costs here what the plain index of the owner costs and either may
    // win. Without the plain one the plan shows whether the new index holds all that the sum asks for. The free choice on
    // vacuumed rows (203,000 files) is in verify-WP-18.md.
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('DROP INDEX files_owner_person_id_index');
    VaultPapers::rows($this->person->id, 500);
    foreach (range(1, 5) as $i) {
        VaultPapers::rows(PeopleFixtures::patient("Person {$i}")[1]->id, 300);
    }

    expect(cixPlan('sum("size_bytes")'))->toContain('Index Only Scan using files_vault_owner_size_index');
});

it('counts the open uploads of one login in one vault through the index of the person or of the login', function (): void {
    // Open uploads of somebody else: with an empty table the index of the expiry would do as well.
    [$user, $other] = PeopleFixtures::patient('Kamal Hossain');
    DB::insert("INSERT INTO upload_sessions (id, user_id, person_id, status, page_count, from_pdf, original_size_bytes, target_bytes, expires_at)
        SELECT uuidv7(), ?, ?, 'received', 1, false, 1, 1048576, '2027-01-15 12:00:00+00' FROM generate_series(1, 500)", [$user->id, $other->id]);

    expect(cixPlan('from "upload_sessions"'))->toMatch('/Index (Only )?Scan (using|on) upload_sessions_(person|user)_id_index/');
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
