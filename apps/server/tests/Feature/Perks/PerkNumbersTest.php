<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Perks\Models\InviteRedemption;
use App\Modules\Perks\Support\InviteCodes;
use App\Modules\Perks\Support\TokenPurse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoctorMoneyPagesContract;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PerkFixtures as Perks;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/* The page with the sums of tokens and the numbers of invites (WP-14c): sums and counts, never a name and never one person. */

beforeEach(function (): void {
    Pay::boot();
    $this->page = function (): array {
        Back::signIn(OfficeFixtures::office(['FIN'], 'Fay Finance'));
        $page = json_decode((string) json_encode(OfficeFixtures::visit('/admin/perks/tokens')->assertOk()->viewData('page')), true);
        expect(DoctorMoneyPagesContract::mismatches('admin/perks/tokens', $page['props']))->toBe([]);

        return $page['props'];
    };
});

it('is at zero on the first day', function (): void {
    expect(($this->page)())->toMatchArray(['tokens' => ['open' => 0, 'worthTaka' => 0, 'putAside' => 0, 'given' => 0, 'spent' => 0, 'ended' => 0, 'perTaka' => 120, 'perTakaPaid' => 1, 'mostBp' => 1000],
        'sources' => [], 'invites' => ['isOpen' => true, 'friends' => 0, 'counted' => 0, 'passedOver' => 0, 'inviters' => 0]]);
});

it('says what is open and what it is worth, what ended, and where the tokens of the last days came from', function (): void {
    $user = User::factory()->create();
    Perks::tokens($user->id, 6000);
    $old = Perks::tokens($user->id, 2400);
    Pay::commitChecks();
    Perks::past('token_lots', $old->id, ['expires_at' => '2026-12-14 00:00:00+06', 'created_at' => '2026-12-01 00:00:00+06']);
    DB::transaction(fn (): int => app(TokenPurse::class)->end($user->id));

    expect(($this->page)())->toMatchArray(['tokens' => ['open' => 6000, 'worthTaka' => 50, 'putAside' => 0, 'given' => 8400, 'spent' => 0, 'ended' => 2400, 'perTaka' => 120, 'perTakaPaid' => 1, 'mostBp' => 1000],
        'sources' => [['source' => 'shop_purchase', 'tokens' => 6000]], 'days' => 30]);
});

it('counts the invites of the window and names nobody', function (): void {
    $code = InviteCodes::of(User::factory()->create()->id);
    $invites = array_map(static fn (): InviteRedemption => InviteRedemption::factory()->create(['invite_code_id' => $code->id]), range(1, 4));
    Perks::past('invite_redemptions', $invites[0]->id, ['created_at' => now()->subDays(91)]);
    Perks::inviteCounts($invites[1]);
    $invites[2]->forceFill(['passed_over_at' => now()])->save();
    $page = ($this->page)();

    expect($page['invites'])->toBe(['isOpen' => true, 'friends' => 3, 'counted' => 1, 'passedOver' => 1, 'inviters' => 1])->and($page['inviteDays'])->toBe(90)
        ->and(json_encode($page, JSON_THROW_ON_ERROR))->not->toContain($code->code);
});
