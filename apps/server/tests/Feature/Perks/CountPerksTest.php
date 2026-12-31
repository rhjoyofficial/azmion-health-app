<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Payments\Contracts\EarningHolds;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Perks\Actions\CountPerks;
use App\Modules\Perks\Actions\FillCredits;
use App\Modules\Perks\Jobs\CountPerksJob;
use App\Modules\Perks\Jobs\EndLotsJob;
use App\Modules\Perks\Jobs\RecountLoyaltyJob;
use App\Modules\Perks\Models\LoyaltyStatus;
use App\Modules\Perks\Models\LoyaltyTier;
use App\Modules\Perks\Models\PerkCredit;
use App\Modules\Perks\Models\TokenEarnRule;
use App\Modules\Perks\Models\TokenHold;
use App\Modules\Perks\Models\TokenLot;
use App\Modules\Perks\Support\TokenPages;
use App\Modules\Perks\Support\TokenPurse;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PerkFixtures as Perks;

uses(RefreshDatabase::class);

/*
 * What a finished consult earns (plan-WP-14 decision 6): days later, when the money is final, once, and never so that somebody stands below
 * zero. 500 taka give 500 tokens. The database asks its own clock too, so these tests run today.
 */

beforeEach(function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    Pay::books();
    $this->user = User::factory()->create();
    $this->hold = function (bool $isHeld): void {
        app()->instance(EarningHolds::class, new class($isHeld) implements EarningHolds
        {
            public function __construct(private readonly bool $isHeld) {}

            public function of(string $bookingId): bool
            {
                return $this->isHeld;
            }
        });
    };
    ($this->hold)(false);
    Exceptions::fake()->throwOnReport();
    $this->count = function (): void {
        app()->forgetScopedInstances();
        app()->call([new CountPerksJob, 'handle']);
        Pay::commitChecks();
    };
    $this->tokens = fn (): int => (int) TokenLot::query()->where('user_id', $this->user->id)->sum('remaining');
});

it('gives tokens for the money, once, a year good, and the book holds them', function (): void {
    $credit = Perks::finished($this->user);
    ($this->count)();
    ($this->count)();

    $lot = TokenLot::query()->sole();
    expect($credit->refresh())->state->toBe('counted')->base_taka->toBe(500)->tokens->toBe(500)
        ->and($lot)->user_id->toBe($this->user->id)->source->toBe('service_purchase')->remaining->toBe(500)
        ->and((int) round(now()->diffInDays($lot->expires_at)))->toBe(365)->and(Perks::tokenBook())->toBe(['T1000' => 500, 'T2000' => 500]);
});

it('waits for the seven days', function (): void {
    $credit = Perks::finished($this->user, daysAgo: 6);
    ($this->count)();
    // The page says only that something is on its way.
    expect($credit->refresh()->state)->toBe('waiting')->and(($this->tokens)())->toBe(0)
        ->and(app(TokenPages::class)->tokens($this->user->id))->toMatchArray(['tokens' => 0, 'parts' => [], 'waiting' => true]);
});

it('counts the money that we kept: not old debts, not what went back', function (array $basket, int $base): void {
    $credit = Perks::finished($this->user, basket: $basket);
    ($this->count)();
    expect($credit->refresh())->state->toBe('counted')->base_taka->toBe($base)->and(($this->tokens)())->toBe($base);
})->with([
    'an old debt in it' => [['dues_added_taka' => 200, 'total_taka' => 700, 'money_paid_taka' => 700], 500],
    'half went back' => [['status' => 'partially_refunded', 'refunded_taka' => 250], 250],
]);

it('drops a consult whose money all went back, for good', function (): void {
    $credit = Perks::finished($this->user);
    Perks::past('checkouts', $credit->checkout_id, ['status' => 'refunded', 'refunded_taka' => 500]);
    ($this->count)();
    expect($credit->refresh()->state)->toBe('dropped')->and(($this->tokens)())->toBe(0);
});

it('asks again the next day while a complaint is open or money is owed back', function (string $why): void {
    $credit = Perks::finished($this->user);
    $bookingId = (string) Checkout::query()->sole()->purpose_id;
    $why === 'complaint' ? ($this->hold)(true)
        : Perks::past('bookings', $bookingId, ['refund_bp' => 5000, 'refund_reason' => 'call_not_enough', 'refund_decided_at' => now(), 'refund_settled_at' => null]);
    ($this->count)();
    expect($credit->refresh()->state)->toBe('waiting')->and($credit->ready_at->isAfter(now()->addHours(23)))->toBeTrue()->and(($this->tokens)())->toBe(0);

    ($this->hold)(false);
    $why === 'debt' && Perks::past('bookings', $bookingId, ['refund_settled_at' => now()]);
    Perks::past('perk_credits', $credit->id, ['ready_at' => now()->subMinute()]);
    app()->forgetScopedInstances();
    app(CountPerks::class)->handle($credit->id);
    expect($credit->refresh()->state)->toBe('counted');
})->with(['complaint', 'debt']);

it('takes the first rule that fits, the narrower one first, and the setting without one', function (): void {
    TokenEarnRule::factory()->create(['transaction_type' => 'any', 'tokens_per_taka' => 2, 'valid_from' => now()->subYear()]);
    TokenEarnRule::factory()->create(['transaction_type' => 'consult', 'tokens_per_taka' => null, 'fixed_tokens' => 3000, 'min_amount_taka' => 1000, 'valid_from' => now()->subYear()]);
    TokenEarnRule::factory()->create(['transaction_type' => 'shop_purchase', 'priority' => 999, 'tokens_per_taka' => 9, 'valid_from' => now()->subYear()]);
    TokenEarnRule::factory()->create(['priority' => 999, 'tokens_per_taka' => 9, 'valid_from' => now()->subDay()]); // Not yet on the day of the consult.
    [$small, $big] = [Perks::finished($this->user), Perks::finished($this->user, 1000)];
    ($this->count)();
    expect($small->refresh()->tokens)->toBe(1000)->and($big->refresh()->tokens)->toBe(3000);

    // For one doctor, or one speciality of the doctor: narrower than a rule for everybody.
    foreach ([['doctor_id', 3], ['speciality_id', 4]] as [$column, $tokens]) {
        $credit = Perks::finished($this->user);
        $doctorId = (string) DB::table('bookings')->where('id', Checkout::query()->findOrFail($credit->checkout_id)->purpose_id)->value('doctor_id');
        $of = $column === 'doctor_id' ? $doctorId : (string) Speciality::factory()->create()->id;
        $column === 'speciality_id' && DB::table('doctor_specialities')->insert(['doctor_id' => $doctorId, 'speciality_id' => $of, 'is_primary' => false]);
        TokenEarnRule::factory()->create([$column => $of, 'tokens_per_taka' => $tokens, 'valid_from' => now()->subYear()]);
        ($this->count)();
        expect($credit->refresh()->tokens)->toBe(500 * $tokens);
    }
});

it('never gives more than the ceiling, and a lower ceiling leaves nobody waiting', function (int $bp, int $tokens): void {
    TokenEarnRule::factory()->create(['tokens_per_taka' => 100, 'valid_from' => now()->subYear()]);
    Perks::default('tokens.max_earn_bp', $bp);
    $credit = Perks::finished($this->user);
    ($this->count)();
    expect($credit->refresh())->state->toBe('counted')->tokens->toBe($tokens)->and(($this->tokens)())->toBe($tokens);
})->with(['a tenth of 500 taka' => [1000, 6000], 'nothing' => [0, 0]]);

describe('the loyalty step', function (): void {
    it('counts consults of the last ninety days, and gives the best step that is reached', function (): void {
        $silver = LoyaltyTier::factory()->create(['measure' => 'spend_taka', 'threshold' => 900, 'discount_bp' => 300, 'valid_from' => now()->subYear()]);
        $gold = LoyaltyTier::factory()->create(['measure' => 'paid_consults', 'threshold' => 3, 'discount_bp' => 500, 'valid_from' => now()->subYear()]);
        Perks::finished($this->user, daysAgo: 300);
        Perks::finished($this->user);
        Perks::finished($this->user, daysAgo: 20);
        ($this->count)();
        $status = LoyaltyStatus::query()->sole();
        expect($status)->spend_taka_window->toBe(1000)->paid_consults_window->toBe(2)->tier_id->toBe($silver->id)->and(($this->tokens)())->toBe(1500);

        Perks::finished($this->user);
        ($this->count)();
        expect($status->refresh()->tier_id)->toBe($gold->id);
    });

    it('is taken away at night when the consults have left the window', function (): void {
        LoyaltyTier::factory()->create(['measure' => 'spend_taka', 'threshold' => 500, 'valid_from' => now()->subYear()]);
        $credit = Perks::finished($this->user);
        ($this->count)();
        Perks::past('perk_credits', $credit->id, ['consult_ended_at' => now()->subDays(91)]);
        app()->call([new RecountLoyaltyJob, 'handle']);
        expect(LoyaltyStatus::query()->sole())->tier_id->toBeNull()->spend_taka_window->toBe(0);
    });
});

describe('the night fills what is missing', function (): void {
    it('writes rows for old consults once, and none for what is not final', function (): void {
        foreach ([400, 8] as $daysAgo) {
            Perks::basketOfFinished($this->user, daysAgo: $daysAgo);
        }
        $open = Perks::basketOfFinished($this->user);
        Perks::past('consults', (string) DB::table('consults')->where('booking_id', Checkout::query()->findOrFail($open)->purpose_id)->value('id'), ['service_outcome' => null]);

        expect(app(FillCredits::class)->handle())->toBe(2)->and(app(FillCredits::class)->handle())->toBe(0);
        ($this->count)();
        expect(($this->tokens)())->toBe(1000);
    });
});

describe('tokens end', function (): void {
    it('takes what is over out of the book, and leaves what is put aside or still good', function (): void {
        [$over, $held, $good] = [Perks::tokens($this->user->id, 1000), Perks::tokens($this->user->id, 2400), Perks::tokens($this->user->id, 700)];
        $basket = Checkout::factory()->create(['payer_user_id' => $this->user->id, 'token_discount_taka' => 20, 'tokens_per_taka_snapshot' => 120, 'tokens_spent' => 2400, 'total_taka' => 480, 'status' => 'awaiting_payment']);
        TokenHold::query()->create(['checkout_id' => $basket->id, 'lot_id' => $held->id, 'tokens' => 2400]);
        foreach ([$over, $held] as $lot) {
            Perks::past('token_lots', $lot->id, ['expires_at' => now()->subMinute()]);
        }
        app()->call([new EndLotsJob, 'handle']);
        app()->call([new EndLotsJob, 'handle']);
        Pay::commitChecks();

        expect($over->refresh())->remaining->toBe(0)->expired_tokens->toBe(1000)->and($held->refresh()->remaining)->toBe(2400)->and($good->refresh()->remaining)->toBe(700)
            ->and(Perks::tokenBook())->toBe(['T1000' => 4100, 'T2000' => 3100, 'T3100' => 1000]);
    });
});

/*
 * The condition of the lead (31 Dec 2026): the row that waited goes after `retention.perks.years`, the tokens stay two years longer with the
 * money records. Here it goes with every foreign key awake, as the job of the retention will do it; only the guard "never removed" sleeps.
 */
it('keeps the book of the tokens right when the row of a consult is deleted after its years', function (): void {
    $credit = Perks::finished($this->user);
    ($this->count)();
    Perks::past('perk_credits', $credit->id, ['consult_ended_at' => now()->subYears(5)->subDay()]);
    Perks::past('consults', (string) DB::table('consults')->value('id'), ['ended_at' => now()->subYears(5)->subDay()]);
    DB::statement('ALTER TABLE perk_credits DISABLE TRIGGER perk_credits_no_delete');
    expect(PerkCredit::query()->whereKey($credit->id)->delete())->toBe(1);
    Pay::commitChecks();
    DB::statement('ALTER TABLE perk_credits ENABLE TRIGGER perk_credits_no_delete');

    // Nothing writes it again, so nothing earns twice.
    expect(app(FillCredits::class)->handle())->toBe(0);
    ($this->count)();
    app()->call([new RecountLoyaltyJob, 'handle']);
    expect(Perks::tokenBook())->toBe(['T1000' => 500, 'T2000' => 500])->and(LoyaltyStatus::query()->sole()->paid_consults_window)->toBe(0);

    // Its tokens are used and end as all others.
    Perks::past('token_lots', TokenLot::query()->sole()->id, ['expires_at' => now()->subMinute()]);
    app()->call([new EndLotsJob, 'handle']);
    Pay::commitChecks();
    expect(Perks::tokenBook())->toBe(['T1000' => 500, 'T3100' => 500]);
});

it('takes no tokens for a consult that has not counted, from no program', function (): void {
    $credit = Perks::finished($this->user);
    expect(fn () => DB::transaction(function () use ($credit): void {
        app(TokenPurse::class)->earn($credit->forceFill(['tokens' => 10_000_000]));
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }))->toThrow(QueryException::class, 'has no counted credit of 10000000 tokens');
});
