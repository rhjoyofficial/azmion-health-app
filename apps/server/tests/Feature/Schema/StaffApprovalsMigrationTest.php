<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/*
 * Migration 009100 (staff_approvals, departure FIX-1) came after the plan's six WP-09 migrations, so the down-and-up
 * test in Wp09SchemaTest does not list it (step 6 round trip, verify-WP-09.md "Where the plan's words and the real
 * commands differ"). This proves its own down() and up(), as RuleSetContributorsTest does for 009060: the table, the
 * guard function and its trigger go, then come back.
 */

it('takes the staff_approvals migration down and up again: the table, its guard function and trigger go and come back', function (): void {
    $migration = require database_path('migrations/2026_12_19_009100_create_staff_approvals_table.php');

    $migration->down();
    expect(DB::scalar("SELECT to_regclass('public.staff_approvals')"))->toBeNull()
        ->and(DB::scalar("SELECT count(*) FROM pg_proc WHERE proname = 'staff_approvals_guard'"))->toBe(0)
        ->and(DB::scalar("SELECT count(*) FROM pg_trigger WHERE tgname = 'staff_approvals_guard'"))->toBe(0);

    $migration->up();
    expect(DB::scalar("SELECT to_regclass('public.staff_approvals')"))->not->toBeNull()
        ->and(DB::scalar("SELECT count(*) FROM pg_proc WHERE proname = 'staff_approvals_guard'"))->toBe(1)
        ->and(DB::scalar("SELECT count(*) FROM pg_trigger WHERE tgname = 'staff_approvals_guard'"))->toBe(1)
        ->and(DB::scalar("SELECT count(*) FROM pg_constraint WHERE conrelid = 'staff_approvals'::regclass AND contype = 'c'"))->toBeGreaterThanOrEqual(8)
        ->and(DB::scalar("SELECT count(*) FROM pg_indexes WHERE tablename = 'staff_approvals' AND indexname = 'staff_approvals_one_pending_unique'"))->toBe(1);
});
