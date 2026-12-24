<?php

declare(strict_types=1);

use App\Modules\Doctors\Models\Doctor;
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

it('finds the patients who share with a doctor from the grants of that doctor', function (): void {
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
    // With a handful of doctors any way is as good: enough of them, so that the planner has a reason to choose.
    Doctor::factory()->count(300)->create(['full_name' => 'Karim Ali']);
    $plan = sixPlan('/ilike/i', fn () => app(ShareableDoctors::class)->search('Farhana', 20));

    expect($plan)->toContain('doctors_full_name_trgm_index');
});
