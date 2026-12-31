<?php

declare(strict_types=1);

use App\Core\DataRights\HealthRecord\HealthRecordRule;
use App\Core\DataRights\HealthRecord\HealthRecordYears;
use App\Core\DataRights\Retention\RetentionTerm;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\HealthRecordFixtures;
use Tests\Support\IndexPlan;

/* The night of the health records with many people, and with somebody who has very much in it (plan-WP-25 decision 7). */

beforeEach(function (): void {
    $this->clock = HealthRecordFixtures::boot();
});

it('starts with the people who are here for long enough, and finds them by an index among 200,000', function (): void {
    DB::statement("INSERT INTO persons (id, display_name, birth_date, sex, preferred_language, completeness_pct, created_by, created_at, updated_at) SELECT uuidv7(), 'P', '1980-01-01', 'female', 'bn', 0, ?, now() - (n % 1500) * interval '1 day', now() FROM generate_series(1, 200000) n", [User::factory()->create()->id]);
    $asked = [];
    DB::listen(function (QueryExecuted $query) use (&$asked): void {
        if (str_contains($query->sql, 'AS past')) {
            $asked[] = [$query->sql, $query->bindings];
        }
    });
    app(HealthRecordRule::class)->count(new RetentionTerm(HealthRecordYears::RULE, 5, $this->clock->now()));

    expect($asked)->toHaveCount(1)->and(IndexPlan::of(...$asked[0]))->toMatch('/(Index Scan using|Index Only Scan using|Bitmap Index Scan on) persons_created_index/');
});

it('ends ten years with 2,000 values and 300 papers in one go, and asks the database no more often than for a small record', function (): void {
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    $small = HealthRecordFixtures::whole();
    HealthRecordFixtures::older('9 years');
    HealthRecordFixtures::night();
    $this->clock->advance('24 hours');
    $queries = 0;
    HealthRecordFixtures::night();
    $ofSmall = $queries;
    expect(HealthRecordFixtures::left($small['person']))->toBe([]);

    // Each person has a transaction of their own; here they share that of the test, so what the first one tightened is loosened again.
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    $big = HealthRecordFixtures::whole('Karim Ali');
    $person = $big['person']->id;
    DB::statement("INSERT INTO files (id, bucket, object_key, mime, size_bytes, sha256, encryption, owner_person_id)
        SELECT uuidv7(), 'clinical-docs', 'big/' || n, 'application/pdf', 1000, sha256(n::text::bytea), 'bucket', ? FROM generate_series(1, 300) n", [$person]);
    DB::statement("INSERT INTO vault_items (id, person_id, kind, title, source, file_id, occurred_on, uploaded_by, status, created_at, updated_at)
        SELECT uuidv7(), ?, 'report', 'Blood test', 'upload', f.id, now()::date, ?, 'active', now(), now() FROM files f WHERE f.object_key LIKE 'big/%'", [$person, $big['user']->id]);
    DB::statement("INSERT INTO observations (id, person_id, code, label, value_num, unit, source, observed_at, entered_by, is_critical, danger_check, created_at, updated_at)
        SELECT uuidv7(), ?, 'potassium', 'Potassium', 4.2, 'mmol/L', 'report', now(), ?, false, 'checked', now(), now() FROM generate_series(1, 2000) n", [$person, $big['user']->id]);
    HealthRecordFixtures::older('9 years');
    $queries = 0;
    HealthRecordFixtures::night();

    // The lines of the log go 500 at a time, and each file is a transaction of its own after the record is gone.
    $ofFiles = 300 * 8;
    expect(HealthRecordFixtures::left($big['person']))->toBe([])->and(DB::table('observations')->count())->toBe(0)
        ->and(DB::table('files')->where('object_key', 'like', 'big/%')->whereNull('deleted_at')->count())->toBe(0)
        ->and($queries)->toBeLessThan($ofSmall + 20 + $ofFiles);
});
