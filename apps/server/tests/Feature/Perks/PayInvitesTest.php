<?php

declare(strict_types=1);

use App\Core\Http\ListQuery;
use App\Models\User;
use App\Modules\Payments\Contracts\EarningHolds;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Perks\Actions\CountPerks;
use App\Modules\Perks\Actions\PayInvites;
use App\Modules\Perks\Actions\RedeemInvite;
use App\Modules\Perks\Models\InviteRedemption;
use App\Modules\Perks\Models\PerkCredit;
use App\Modules\Perks\Models\TokenLot;
use App\Modules\Perks\Support\InviteCodes;
use App\Modules\Perks\Support\TokenHistory;
use App\Modules\Perks\Support\TokenPages;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PerkFixtures as Perks;

uses(RefreshDatabase::class);

/*
 * An invited friend comes, pays and is treated; on the first of a month the inviter gets 6,000 tokens for it, once (plan-WP-14 decision 7).
 * The database asks its own clock which month it is, so these tests run today and move the day of the counting instead.
 */

beforeEach(function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    Pay::books();
    Exceptions::fake()->throwOnReport();
    $this->inviter = User::factory()->create();
    $this->month = CarbonImmutable::now('Asia/Dhaka')->startOfMonth();
    $this->isHeld = false;
    app()->instance(EarningHolds::class, new class(fn (): bool => $this->isHeld) implements EarningHolds
    {
        public function __construct(private readonly Closure $isHeld) {}

        public function of(string $bookingId): bool
        {
            return ($this->isHeld)();
        }
    });
    $this->friend = function (?User $inviter = null, ?string $phone = null): User {
        $friend = User::factory()->create();
        app(RedeemInvite::class)->handle($friend, InviteCodes::of(($inviter ?? $this->inviter)->id)->code, $phone === null ? null : hash('sha256', $phone, true));

        return $friend;
    };
    // Counted before this month began, unless it is said otherwise.
    $this->treated = function (User $friend, int $taka = 500, bool $lastMonth = true): PerkCredit {
        $credit = Perks::finished($friend, $taka);
        app()->forgetScopedInstances();
        app(CountPerks::class)->handle($credit->id);
        $lastMonth && Perks::past('perk_credits', $credit->id, ['counted_at' => $this->month->subDay()->utc()]);

        return $credit->refresh();
    };
    $this->pay = function (?User $inviter = null, ?CarbonImmutable $month = null): void {
        app()->forgetScopedInstances();
        app(PayInvites::class)->handle(InviteCodes::of(($inviter ?? $this->inviter)->id)->id, $month ?? $this->month);
        Pay::commitChecks();
    };
    $this->got = fn (?User $who = null): int => (int) TokenLot::query()->where('user_id', ($who ?? $this->inviter)->id)->where('source', 'invite')->sum('amount');
    $this->problem = function (Closure $do): string {
        try {
            $do();
        } catch (PaymentProblem $e) {
            return $e->problem;
        }

        return 'none';
    };
});

it('pays the inviter once for a friend who was treated, and the friend what the setting says', function (): void {
    Perks::default('invite.reward_tokens_new_user', 1200);
    $friend = ($this->friend)();
    ($this->pay)();
    expect(($this->got)())->toBe(0); // Coming alone brings nothing.

    ($this->treated)($friend);
    ($this->pay)(month: $this->month->addMonth()); // Asked once this month already.
    ($this->pay)(month: $this->month->addMonth());

    expect(($this->got)())->toBe(6000)->and(($this->got)($friend))->toBe(1200)
        ->and(InviteRedemption::query()->sole())->qualified_at->not->toBeNull()->passed_over_at->toBeNull();
});

it('waits for the month to end, for a complaint, and for money that is still here', function (string $why): void {
    $friend = ($this->friend)();
    $credit = ($this->treated)($friend, $why === 'too little' ? 49 : 500, $why !== 'this month');
    $this->isHeld = $why === 'complaint';
    if ($why === 'money went back') {
        Perks::past('checkouts', $credit->checkout_id, ['status' => 'partially_refunded', 'refunded_taka' => 460]);
    }
    ($this->pay)();
    expect(($this->got)())->toBe(0)->and(InviteRedemption::query()->sole()->asked_month?->toDateString())->toBe($this->month->toDateString());

    // The complaint is over on the 3rd: the next day pays nobody, the next month does.
    $this->isHeld = false;
    ($this->pay)();
    expect(($this->got)())->toBe(0);
    if ($why === 'this month') {
        Perks::past('perk_credits', $credit->id, ['counted_at' => $this->month->subDay()->utc()]); // As the next month sees it.
    } elseif ($why !== 'complaint') {
        ($this->treated)($friend); // A later consult can still count.
    }
    ($this->pay)(month: $this->month->addMonth());
    expect(($this->got)())->toBe(6000);
})->with(['this month', 'complaint', 'money went back', 'too little']);

it('waits for a consult that was counted in the first hours of this month in Dhaka', function (): void {
    $credit = ($this->treated)(($this->friend)());
    Perks::past('perk_credits', $credit->id, ['counted_at' => $this->month->addHour()->utc()]);
    ($this->pay)();
    expect(($this->got)())->toBe(0)->and(InviteRedemption::query()->sole()->qualified_at)->toBeNull();

    Perks::past('perk_credits', $credit->id, ['counted_at' => $this->month->subHour()->utc()]); // As the next month sees it.
    ($this->pay)(month: $this->month->addMonth());
    expect(($this->got)())->toBe(6000);
});

it('pays ten in ninety days, and never again whom it passed over', function (): void {
    Pay::set('invite.max_rewards', 1);
    foreach ([1, 2] as $_) {
        ($this->treated)(($this->friend)());
    }
    ($this->pay)();
    Pay::set('invite.max_rewards', 10);
    ($this->pay)(month: $this->month->addMonth());
    expect(($this->got)())->toBe(6000)->and(InviteRedemption::query()->whereNotNull('passed_over_at')->count())->toBe(1);
});

it('pays once for a phone, also with two inviters', function (): void {
    $other = User::factory()->create();
    ($this->treated)(($this->friend)(phone: 'one phone'));
    ($this->treated)(($this->friend)($other, 'one phone'));
    ($this->pay)();
    ($this->pay)($other);
    expect(($this->got)())->toBe(6000)->and(($this->got)($other))->toBe(0);
});

it('takes a code until the first basket, never the own one, nor of somebody whom you invited', function (): void {
    $redeem = app(RedeemInvite::class);
    $friend = ($this->friend)();
    [$own, $theirs] = [InviteCodes::of($this->inviter->id)->code, InviteCodes::of($friend->id)->code];
    $late = User::factory()->create();
    Perks::basketOfFinished($late);

    expect(($this->problem)(fn () => $redeem->handle($this->inviter, $own, null)))->toBe('invite_wrong')
        ->and(($this->problem)(fn () => $redeem->handle($this->inviter, $theirs, null)))->toBe('invite_wrong')
        ->and(($this->problem)(fn () => $redeem->handle(User::factory()->create(), 'NOBODY99', null)))->toBe('invite_wrong')
        ->and(($this->problem)(fn () => $redeem->handle($friend, $own, null)))->toBe('invite_taken')
        ->and(($this->problem)(fn () => $redeem->handle($late, $own, null)))->toBe('invite_late');
});

it('stops new codes with the switch, and still pays for friends of before', function (): void {
    ($this->treated)(($this->friend)());
    Pay::set('invite.enabled', false);
    $code = InviteCodes::of($this->inviter->id)->code;
    expect(($this->problem)(fn () => app(RedeemInvite::class)->handle(User::factory()->create(), $code, null)))->toBe('invites_paused');
    ($this->pay)();
    expect(($this->got)())->toBe(6000);
});

it('shows the inviter one line for a month: no day, no name, no number of friends', function (): void {
    foreach ([1, 2] as $_) {
        ($this->treated)(($this->friend)());
    }
    ($this->pay)();
    $lines = app(TokenHistory::class)->of($this->inviter->id, ListQuery::from(new Request))['data'];

    expect($lines)->toHaveCount(1)->and($lines[0])->toMatchArray(['what' => 'invite', 'tokens' => 12000, 'day' => null, 'month' => $this->month->subMonth()->format('Y-m')])
        ->and(app(TokenPages::class)->invites($this->inviter->id))->toBe(['code' => InviteCodes::of($this->inviter->id)->code, 'friends_counted' => 2, 'tokens' => 12000]);
});

it('stays paid when the row of the consult is deleted after its years', function (): void {
    $credit = ($this->treated)(($this->friend)());
    ($this->pay)();
    DB::statement('ALTER TABLE perk_credits DISABLE TRIGGER perk_credits_no_delete');
    expect(PerkCredit::query()->whereKey($credit->id)->delete())->toBe(1);
    Pay::commitChecks();
    DB::statement('ALTER TABLE perk_credits ENABLE TRIGGER perk_credits_no_delete');
    ($this->pay)(month: $this->month->addMonth());
    expect(($this->got)())->toBe(6000)->and(Perks::tokenBook()['T2000'])->toBe(6500);
});
