<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\AuditLogFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OfficeFixtures;

/*
 * Every search of the audit log reads an index and stops after its page, also when the month holds many rows (plan-WP-24 decision 18).
 * The questions are the ones the page really sends, and PostgreSQL chooses freely.
 */

beforeEach(function (): void {
    $this->withoutVite();
    FlowsFixtures::boot();
    BookingFixtures::shop();
    $this->admin = AccessFixtures::staff(['ADM']);
    OfficeFixtures::signIn($this->admin);
    // 60,000 rows of one month: 300 logins, 40 actions and one that is rare, as many things as rows.
    DB::statement(<<<'SQL'
        INSERT INTO audit_logs (occurred_at, actor_user_id, action, subject_type, subject_id, row_hash)
        SELECT timestamptz '2027-01-01 00:00:00+00' + n * interval '44 seconds', ('01944444-0000-7000-8000-' || lpad((n % 300)::text, 12, '0'))::uuid,
            CASE WHEN n % 20000 = 0 THEN 'rare.action' ELSE 'thing.action_' || (n % 40) END, CASE WHEN n % 3 = 0 THEN 'consults' ELSE 'settings' END,
            ('01955555-0000-7000-8000-' || lpad(n::text, 12, '0'))::uuid, decode('00', 'hex')
        FROM generate_series(1, 60000) AS n
        SQL);
    DB::statement('ANALYZE audit_logs');
});

it('reads an index and never sorts the month', function (array $asked, string $index): void {
    $url = (string) AuditLogFixtures::ask($asked)->headers->get('Location');
    foreach ([false, true] as $isNext) {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $page = AuditLogFixtures::props($url);
        $sent = array_values(array_filter(DB::getQueryLog(), fn (array $one): bool => str_contains($one['query'], 'from "audit_logs"')));
        DB::disableQueryLog();
        expect($sent)->toHaveCount(1);
        $plan = collect(DB::select('EXPLAIN (ANALYZE, BUFFERS OFF, TIMING OFF) '.$sent[0]['query'], $sent[0]['bindings']))->pluck('QUERY PLAN')->implode("\n");

        // The month before is empty and has no use for an index. A handful of rows may be sorted: what counts is how many are touched.
        expect($plan)->toContain("audit_logs_2027_01_{$index}")->not->toContain('Seq Scan on audit_logs_2027_01')
            // Some more than the page, never the month.
            ->and(collect(explode("\n", $plan))->max(fn (string $line): float => preg_match('/actual rows=([\d.]+)/', $line, $rows) === 1 ? (float) $rows[1] : 0))->toBeLessThan(1000);
        if ($page['rows']['links']['next'] === null) {
            break;
        }
        $url = $page['rows']['links']['next'];
    }
})->with([
    'a time alone' => [[], 'occurred_at_id'],
    'who' => [['actor' => '01944444-0000-7000-8000-000000000007'], 'actor_user_id'],
    'a rare action' => [['action' => 'rare.action'], 'action_occurred_at'],
    'a thing' => [['kind' => 'settings', 'id' => '01955555-0000-7000-8000-000000000007'], 'subject_type_subject_id'],
]);

it('serves the medical lead from the index of the time', function (): void {
    OfficeFixtures::signIn(AccessFixtures::staff(['ML']));
    $page = AuditLogFixtures::search(['reason' => 'A question of the health authority']);

    expect($page['rows']['data'])->toHaveCount(50);
});
