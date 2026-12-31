<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Perks\Models\TokenEarnRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/* The database rules of WP-14c (2026_12_31_014030): no rule for earning goes on, or gets in front of others, without a second person. */

const WP14C_MIGRATION = 'migrations/2026_12_31_014030_two_people_for_earn_rules.php';

function wp14c_agree(TokenEarnRule $rule, int $priority, ?int $until = null): void
{
    $asked = MoneyApproval::query()->create(['kind' => 'earn_rule', 'subject_id' => $rule->id, 'amount_taka' => 0, 'reason' => 'More tokens in January.', 'payload' => ['priority' => $priority, 'until' => $until],
        'payload_hash' => str_repeat('a', 32), 'requested_by' => User::factory()->create()->id, 'expires_at' => now()->addWeek()]);
    $asked->update(['status' => 'approved', 'decided_by' => User::factory()->create()->id]);
}

it('refuses a rule that is on, or goes on, without a second person who agreed to exactly this', function (): void {
    $rule = TokenEarnRule::factory()->create(['is_active' => false, 'priority' => 100]);
    schemaRefuses(fn () => $rule->refresh()->update(['is_active' => true]), 'a second person must agree');
    schemaRefuses(fn () => DB::table('token_earn_rules')->insert(['name' => 'By hand', 'transaction_type' => 'any', 'tokens_per_taka' => 9, 'valid_from' => now(), 'created_by' => $rule->created_by]), 'a second person must agree');
    wp14c_agree($rule, 200);
    schemaRefuses(fn () => $rule->refresh()->update(['is_active' => true]), 'a second person must agree');
    schemaAccepts(fn () => $rule->refresh()->update(['is_active' => true, 'priority' => 200]));
});

it('asks again for another place or a later end while it is on, and never to stop', function (): void {
    $rule = TokenEarnRule::factory()->create(['priority' => 100, 'valid_to' => now()->addMonth()]);
    schemaRefuses(fn () => $rule->refresh()->update(['priority' => 101]), 'a second person must agree');
    schemaRefuses(fn () => $rule->refresh()->update(['valid_to' => now()->addMonths(2)]), 'a second person must agree');
    schemaRefuses(fn () => $rule->refresh()->update(['valid_to' => null]), 'a second person must agree');
    schemaAccepts(fn () => $rule->refresh()->update(['valid_to' => now()->addWeek()]));
    schemaAccepts(fn () => $rule->refresh()->update(['name' => 'Another name']));
    schemaAccepts(fn () => $rule->refresh()->update(['is_active' => false]));
    schemaAccepts(fn () => $rule->refresh()->update(['priority' => 1]));
});

it('does not go down over a question about a rule', function (): void {
    TokenEarnRule::factory()->create();
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    expect(fn () => (require database_path(WP14C_MIGRATION))->down())->toThrow(RuntimeException::class, 'rule');
});
