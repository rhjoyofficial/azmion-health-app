<?php

declare(strict_types=1);

use App\Modules\Vault\Contracts\ShareableDoctors;
use Illuminate\Support\Facades\DB;
use Tests\Support\IndexPlan;
use Tests\Support\PeopleFixtures;
use Tests\Support\ShareFixtures;
use Tests\Support\VaultFixtures;

/*
 * The real queries of the share pages (plan-WP-18, Proof): none of them walks a table that grows with every patient. The query is
 * the one the page or the Action runs, caught on its way.
 */

beforeEach(function (): void {
    ShareFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    [$this->doctor, $this->doctorId] = VaultFixtures::doctor();
    $this->item = VaultFixtures::item($this->person);
    VaultFixtures::shareWithDoctor($this->item, $this->doctorId);
});

/** The plan of the one query $work runs whose text matches. */
function sixPlan(string $pattern, Closure $work): string
{
    $found = [];
    $listen = true;
    DB::listen(function ($query) use (&$found, &$listen, $pattern): void {
        if ($listen && preg_match($pattern, $query->sql) === 1) {
            $found[] = [$query->sql, $query->bindings];
        }
    });
    $work();
    $listen = false;
    expect($found)->not->toBe([]);

    return IndexPlan::of(...$found[0]);
}

/**
 * Copies one row so many times, each with these other values (SQL), and tells the planner about them. On a table of a few rows
 * every way is as good as another, so the plan says nothing about the query.
 *
 * @param  array<string, string>  $change
 */
function sixCopies(string $table, string $id, int $times, array $change): void
{
    $values = implode(', ', array_map(fn (string $column, string $sql): string => "'{$column}', {$sql}", array_keys($change), $change));
    // Without the columns the database works out by itself.
    $columns = DB::table('information_schema.columns')->whereRaw('table_schema = current_schema()')->where('table_name', $table)->where('is_generated', 'NEVER')->pluck('column_name');
    DB::statement("INSERT INTO {$table} ({$columns->implode(', ')}) SELECT {$columns->map(fn (string $column): string => "made.{$column}")->implode(', ')} FROM {$table} one, generate_series(1, {$times}) n,
        LATERAL jsonb_populate_record(one, jsonb_build_object({$values})) made WHERE one.id = ?", [$id]);
    DB::statement("ANALYZE {$table}");
}

/** The id of copy n: the same in each table, so that the copies belong together. */
function sixId(string $kind): string
{
    return "md5('{$kind}' || n)::uuid";
}

/** 3000 more doctors, each with a login. */
function sixManyDoctors(): void
{
    sixCopies('users', test()->doctor->id, 3000, ['id' => sixId('doctor'), 'phone_enc' => 'NULL', 'phone_hash' => 'NULL', 'email' => "'doctor-' || n || '@example.test'"]);
    sixCopies('doctors', test()->doctorId, 3000, ['id' => sixId('doctor'), 'user_id' => sixId('doctor'), 'bmdc_number' => "'SAMPLE-9' || n", 'full_name' => "'Karim Ali ' || n"]);
    // New words wait in a list of the word index that every search reads through; vacuum files them, and never runs in a test.
    DB::select("SELECT gin_clean_pending_list('doctors_full_name_trgm_index')");
}

it('finds the patients who share with a doctor from the grants of that doctor', function (): void {
    // 3000 patients, each of whom shares a paper with another doctor.
    sixManyDoctors();
    sixCopies('persons', $this->person->id, 3000, ['id' => sixId('patient'), 'user_id' => 'NULL']);
    sixCopies('vault_items', $this->item->id, 3000, ['id' => sixId('paper'), 'person_id' => sixId('patient')]);
    sixCopies('access_grants', (string) DB::table('access_grants')->where('item_id', $this->item->id)->value('id'), 3000,
        ['id' => sixId('grant'), 'person_id' => sixId('patient'), 'item_id' => sixId('paper'), 'grantee_id' => sixId('doctor')]);
    $plan = sixPlan('/ends_at.*limit 21/is', fn () => ShareFixtures::console($this->doctor, '/console/shared-records')->assertOk());

    expect($plan)->toContain('access_grants_grantee_active_index')
        ->and($plan)->not->toContain('Seq Scan on vault_items')
        ->and($plan)->not->toContain('Seq Scan on access_grants');
});

it('finds the shared papers of one patient from the papers of that patient', function (): void {
    $plan = sixPlan('/from "vault_items".*limit 21/is', fn () => ShareFixtures::console($this->doctor, "/console/shared-records/{$this->person->id}")->assertOk());

    expect($plan)->toContain('vault_items_person_list_index')
        ->and($plan)->toMatch('/access_grants_\w+_(index|unique)/')
        ->and($plan)->not->toContain('Seq Scan on vault_items');
});

it('reads the papers of the share form from the index of the list', function (): void {
    $plan = sixPlan('/from "vault_items".*limit 21/is', fn () => ShareFixtures::page($this->user, ShareFixtures::url($this->person, '/new')));

    expect($plan)->toContain('vault_items_person_list_index')
        ->and($plan)->toContain('Presorted Key: vault_items.occurred_on')
        ->and($plan)->not->toMatch('/(^|->)\s*Sort\s+\(/m');
});

it('finds a doctor by a part of the name from the word index', function (): void {
    sixManyDoctors();
    $plan = sixPlan('/ilike/i', fn () => app(ShareableDoctors::class)->search('Farhana', 20));

    expect($plan)->toContain('doctors_full_name_trgm_index');
});
