<?php

declare(strict_types=1);

use App\Core\Ledger\EntryKind;
use App\Models\User;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use App\Modules\Perks\Models\InviteCode;
use App\Modules\Perks\Models\InviteRedemption;
use App\Modules\Perks\Models\TokenLot;
use Database\Factories\Perks\TokenLotFactory;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\PerkFixtures as Perks;

uses(RefreshDatabase::class);

/*
 * What the database itself holds of earning (2026_12_31_014020), whatever a program forgets: no tokens of a consult without its counted row,
 * no invite without money that is still here, at most so many for one inviter and one for a phone.
 */

beforeEach(function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    $this->user = User::factory()->create();
    $this->basket = fn (?string $payer = null): Checkout => tap(Checkout::factory()->paid()->create(['payer_user_id' => $payer ?? $this->user->id]),
        static fn (Checkout $basket) => Payment::factory()->paid()->create(['checkout_id' => $basket->id, 'amount_taka' => $basket->total_taka]));
    $this->lot = function (Checkout $basket, int $tokens): void {
        TokenLot::query()->create(['user_id' => $this->user->id, 'source' => 'service_purchase', 'source_checkout_id' => $basket->id, 'amount' => $tokens, 'remaining' => $tokens,
            'earned_entry_id' => TokenLotFactory::earn($this->user->id, $tokens, EntryKind::TokenEarn, 'checkout', $basket->id), 'expires_at' => now()->addYear()]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    };
    /** Tells that the invite counts with this basket, as a program would. */
    $this->counts = static fn (InviteRedemption $invite, string $basketId): bool => $invite->refresh()->update(['qualified_at' => now(), 'qualified_checkout_id' => $basketId]);
});

it('makes tokens of a consult only with its counted row and the same number', function (): void {
    $basket = ($this->basket)();
    schemaRefuses(fn () => ($this->lot)($basket, 100), 'has no counted credit of 100 tokens');
    Perks::counted($basket->id, $this->user->id, 100);
    schemaRefuses(fn () => ($this->lot)($basket, 101), 'has no counted credit of 101 tokens');
    schemaAccepts(fn () => ($this->lot)($basket, 100));
});

it('counts an invite only with a basket of the friend that is final since before this month, with money that is here', function (): void {
    $invite = InviteRedemption::factory()->create();
    $friend = $invite->invitee_user_id;
    [$stranger, $new, $small, $gone, $good] = [($this->basket)(), ($this->basket)($friend), ($this->basket)($friend), ($this->basket)($friend), ($this->basket)($friend)];
    foreach ([[$stranger, $this->user->id, 500], [$new, $friend, 500], [$small, $friend, 49], [$gone, $friend, 500], [$good, $friend, 500]] as [$basket, $payer, $taka]) {
        Perks::counted($basket->id, $payer, 0, $taka);
    }
    Perks::past('perk_credits', (string) DB::table('perk_credits')->where('checkout_id', $new->id)->value('id'), ['counted_at' => now()]);
    Perks::past('checkouts', $gone->id, ['status' => 'partially_refunded', 'refunded_taka' => $gone->total_taka - 1]);

    foreach ([$stranger, $new, $small] as $basket) {
        schemaRefuses(fn () => ($this->counts)($invite, $basket->id), 'is not a counted one of the invited person with enough money, final before this month');
    }
    schemaRefuses(fn () => ($this->counts)($invite, $gone->id), 'only 1 taka of basket');
    schemaRefuses(fn () => $invite->refresh()->update(['qualified_at' => now()]), 'invite_redemptions_qualified_pair_check');
    schemaAccepts(fn () => ($this->counts)($invite, $good->id));
    schemaRefuses(fn () => $invite->refresh()->update(['qualified_checkout_id' => $new->id]), 'the basket that counted never changes');
});

it('holds the most rewards of one inviter, one for a phone, and who was passed over', function (): void {
    Perks::default('invite.max_rewards', 1);
    $code = InviteCode::factory()->create();
    [$first, $second, $third] = InviteRedemption::factory()->count(3)->create(['invite_code_id' => $code->id])->all();
    Perks::inviteCounts($first);
    schemaRefuses(fn () => Perks::inviteCounts($second), 'the inviter has 1 rewards in this time already');
    $third->refresh()->update(['passed_over_at' => now()]);
    Perks::default('invite.max_rewards', 10);
    schemaRefuses(fn () => Perks::inviteCounts($third), 'it was passed over and stays so');

    $phone = hash('sha256', 'one phone', true);
    [$one, $other] = [InviteRedemption::factory()->create(['device_fingerprint_hash' => $phone]), InviteRedemption::factory()->create(['device_fingerprint_hash' => $phone])];
    Perks::inviteCounts($one);
    schemaRefuses(fn () => Perks::inviteCounts($other), 'this phone has brought a reward already');
});

it('refuses two people who invite each other, and a reward above the setting', function (): void {
    $mine = InviteCode::factory()->create();
    $invite = InviteRedemption::factory()->create(['invite_code_id' => $mine->id]);
    $theirs = InviteCode::factory()->create(['user_id' => $invite->invitee_user_id]);
    schemaRefuses(fn () => InviteRedemption::factory()->create(['invite_code_id' => $theirs->id, 'invitee_user_id' => $mine->user_id]), 'two people do not invite each other');

    Perks::inviteCounts($invite);
    schemaRefuses(function () use ($invite, $mine): void {
        $entry = TokenLotFactory::earn($mine->user_id, 6001, EntryKind::InviteReward, 'invite_redemption', $invite->id);
        $invite->update(['reward_entry_id' => $entry]);
        TokenLot::query()->create(['user_id' => $mine->user_id, 'source' => 'invite', 'amount' => 6001, 'remaining' => 6001, 'earned_entry_id' => $entry, 'expires_at' => now()->addYear()]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }, '6001 tokens are more than the invite reward');
});

it('does not go back over invites that counted', function (): void {
    Perks::inviteCounts(InviteRedemption::factory()->create());
    schemaRefuses(fn () => (require database_path('migrations/2026_12_31_014020_let_consults_and_invites_earn.php'))->down(), 'cannot go back: 1 invites that counted');
});
