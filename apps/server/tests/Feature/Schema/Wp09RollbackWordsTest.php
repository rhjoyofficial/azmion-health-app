<?php

declare(strict_types=1);

use App\Core\Ids\SystemActor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The refusal of migration 009000's down() (plan-WP-09 Rollback; found by the step 6 round trip). While
 * setting_changes holds a clear or a cancel row the migration does not go down, and its words must name the way that
 * works on a local database. setting_changes is append-only (WP-02 setting_changes_append_only) and no sample part
 * writes it, so `sample:reset` never removes such a row: after an admin cancelled a scheduled change, the words sent
 * the round trip to sample:reset, which ran and changed nothing, and the rollback refused again.
 */

it('refuses to go down while a cancel row exists and names migrate:fresh, never sample:reset, which cannot remove it', function (): void {
    DB::table('setting_definitions')->insert([
        'key' => 'wp09.rollback.int', 'group' => 'test', 'type' => 'int', 'default_value' => '0', 'allowed' => null,
        'edit_permission' => 'settings.edit', 'takes_effect' => 'now', 'is_sensitive' => false,
        'description_en' => 'WP-09 rollback words test definition', 'scope_types' => '{global}',
        'needs_step_up' => false, 'step_up_class' => 'none',
    ]);
    $row = fn (array $values): array => [
        'id' => (string) Str::uuid7(), 'key' => 'wp09.rollback.int', 'scope_type' => 'global', 'scope_id' => null,
        'old_value' => null, 'changed_by' => SystemActor::ID, 'reason' => 'rollback words test', 'changed_at' => DB::raw('now()'), ...$values,
    ];
    $scheduled = $row(['action' => 'set', 'new_value' => '7', 'version' => 1, 'effective_from' => DB::raw("now() + interval '1 day'")]);
    DB::table('setting_changes')->insert($scheduled);
    DB::table('setting_changes')->insert($row(['action' => 'cancel', 'cancels_change_id' => $scheduled['id'], 'new_value' => 'null', 'version' => 2, 'effective_from' => DB::raw('now()')]));

    // Why sample:reset cannot help: the table takes no DELETE at all.
    expect(fn () => DB::transaction(fn () => DB::table('setting_changes')->where('action', 'cancel')->delete()))->toThrow(Exception::class);

    $migration = require database_path('migrations/2026_12_16_009000_add_setting_clear_cancel_and_scope_guard.php');
    $words = null;
    try {
        $migration->down();
    } catch (RuntimeException $refused) {
        $words = $refused->getMessage();
    }

    expect($words)->toBeString()
        ->and((string) $words)->toContain('migrate:fresh')
        ->and((string) $words)->not->toContain('sample:reset')
        ->and(DB::scalar("SELECT count(*) FROM information_schema.columns WHERE table_name = 'setting_changes' AND column_name IN ('action', 'cancels_change_id')"))->toBe(2);
});
