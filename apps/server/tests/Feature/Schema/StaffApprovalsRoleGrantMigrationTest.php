<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;

/*
 * Migration 009110 (the owner's decision B, 21 Dec 2026): staff_approvals takes a third action, staff_roles_admin_grant
 * (a roles save that adds ADM or a role holding foundation.roles.manage, waiting for a second admin), with the requested
 * role codes in a new column role_codes (text[]; set for that action only: 1 to 30 codes, each a role code, no NULL).
 * The guard function keeps the request set once, role_codes included. 009100 is not edited: the new migration replaces
 * the action CHECK and the guard function, and its down() gives both their 009100 form back. While a role grant request
 * exists the down() refuses (no row is ever deleted) and names the way that works on a local database.
 */

const ROLE_GRANT_MIGRATION = 'migrations/2026_12_21_009110_add_role_grant_to_staff_approvals.php';

function roleGrantMigrationColumn(): int
{
    return (int) DB::scalar("SELECT count(*) FROM information_schema.columns WHERE table_name = 'staff_approvals' AND column_name = 'role_codes'");
}

function roleGrantMigrationCheck(string $name): string
{
    return (string) DB::scalar("SELECT coalesce(max(pg_get_constraintdef(oid)), '') FROM pg_constraint WHERE conrelid = 'staff_approvals'::regclass AND conname = ?", [$name]);
}

function roleGrantMigrationGuardSource(): string
{
    return (string) DB::scalar("SELECT coalesce(max(prosrc), '') FROM pg_proc WHERE proname = 'staff_approvals_guard'");
}

/**
 * A staff_approvals row by SQL; returns the database error, or null when it was written.
 *
 * @param  array<string, mixed>  $values
 */
function roleGrantMigrationInsert(User $requester, User $target, array $values): ?string
{
    try {
        DB::transaction(fn () => DB::table('staff_approvals')->insert([
            'id' => (string) Str::uuid7(), 'action' => 'staff_roles_admin_grant', 'target_user_id' => $target->id,
            'requested_by' => $requester->id, 'payload_hash' => DB::raw("decode(repeat('ab', 32), 'hex')"), 'new_phone_enc' => null,
            'reason' => 'Night shift lead', 'status' => 'pending', 'expires_at' => DB::raw("now() + interval '1 hour'"),
            'role_codes' => '{ADM,OPS}', ...$values,
        ]));
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    return null;
}

it('takes migration 009110 down and up again: the third action, role_codes and its CHECK go, and come back with the guard', function (): void {
    $migration = require database_path(ROLE_GRANT_MIGRATION);

    $migration->down();
    expect(roleGrantMigrationColumn())->toBe(0)
        ->and(roleGrantMigrationCheck('staff_approvals_action_check'))->toContain('staff_phone_change')
        ->and(roleGrantMigrationCheck('staff_approvals_action_check'))->not->toContain('staff_roles_admin_grant')
        ->and(roleGrantMigrationCheck('staff_approvals_role_codes_check'))->toBe('')
        ->and(roleGrantMigrationGuardSource())->toContain('is set once')
        ->and(roleGrantMigrationGuardSource())->not->toContain('role_codes');

    $migration->up();
    expect(roleGrantMigrationColumn())->toBe(1)
        ->and(roleGrantMigrationCheck('staff_approvals_action_check'))->toContain('staff_roles_admin_grant')
        ->and(roleGrantMigrationCheck('staff_approvals_role_codes_check'))->not->toBe('')
        ->and(roleGrantMigrationGuardSource())->toContain('role_codes')
        ->and((int) DB::scalar("SELECT count(*) FROM pg_trigger WHERE tgname = 'staff_approvals_guard'"))->toBe(1);
});

it('refuses to go down while a role grant request exists, and names migrate:fresh, never sample:reset', function (): void {
    AccessFixtures::boot();
    $requester = AccessFixtures::staff(['ADM'], 'First Admin');
    $target = AccessFixtures::staff(['OPS'], 'Target Staff');
    expect(roleGrantMigrationInsert($requester, $target, []))->toBeNull();
    $migration = require database_path(ROLE_GRANT_MIGRATION);

    $words = null;
    try {
        $migration->down();
    } catch (RuntimeException $refused) {
        $words = $refused->getMessage();
    }

    expect($words)->toBeString()
        ->and((string) $words)->toContain('migrate:fresh')
        ->and((string) $words)->not->toContain('sample:reset')
        ->and(roleGrantMigrationColumn())->toBe(1);
});

it('holds the shape of a role grant request: role_codes for that action only, 1 to 30 role codes, no NULL, set once', function (): void {
    AccessFixtures::boot();
    $requester = AccessFixtures::staff(['ADM'], 'First Admin');
    $target = AccessFixtures::staff(['OPS'], 'Target Staff');
    $other = AccessFixtures::staff(['OPS'], 'Other Staff');
    $phone = ['action' => 'staff_phone_change', 'new_phone_enc' => 'encrypted-number'];

    expect(roleGrantMigrationInsert($requester, $target, ['role_codes' => null]))->toContain('staff_approvals_role_codes_check')
        ->and(roleGrantMigrationInsert($requester, $target, ['role_codes' => '{}']))->toContain('staff_approvals_role_codes_check')
        ->and(roleGrantMigrationInsert($requester, $target, ['role_codes' => '{ADM,NULL}']))->toContain('staff_approvals_role_codes_check')
        ->and(roleGrantMigrationInsert($requester, $target, ['role_codes' => '{adm}']))->toContain('staff_approvals_role_codes_check')
        ->and(roleGrantMigrationInsert($requester, $target, ['role_codes' => '{'.implode(',', array_fill(0, 31, 'OPS')).'}']))->toContain('staff_approvals_role_codes_check')
        ->and(roleGrantMigrationInsert($requester, $target, [...$phone, 'role_codes' => '{ADM}']))->toContain('staff_approvals_role_codes_check')
        ->and(roleGrantMigrationInsert($requester, $target, ['action' => 'staff_roles_grant', 'role_codes' => null]))->toContain('staff_approvals_action_check')
        // Allowed: a phone change without codes, and a role grant with its codes.
        ->and(roleGrantMigrationInsert($requester, $other, [...$phone, 'role_codes' => null]))->toBeNull()
        ->and(roleGrantMigrationInsert($requester, $target, []))->toBeNull()
        // One open request per account and action.
        ->and(roleGrantMigrationInsert($requester, $target, []))->toContain('staff_approvals_one_pending_unique');

    $id = (string) DB::table('staff_approvals')->where('target_user_id', $target->id)->value('id');
    expect(roleGrantMigrationUpdate($id, ['role_codes' => '{ADM}']))->toContain('staff_approvals_guard')
        ->and(DB::table('staff_approvals')->where('id', $id)->value('role_codes'))->toBe('{ADM,OPS}');
});

/** @param  array<string, mixed>  $values */
function roleGrantMigrationUpdate(string $id, array $values): ?string
{
    try {
        DB::transaction(fn () => DB::table('staff_approvals')->where('id', $id)->update($values));
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    return null;
}
