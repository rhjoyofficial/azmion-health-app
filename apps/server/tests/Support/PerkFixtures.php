<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Modules\Payments\Actions\Checkout\StartPayment;
use App\Modules\Payments\Contracts\Discount;
use App\Modules\Payments\Contracts\DiscountedBasket;
use App\Modules\Payments\Contracts\Discounts;
use App\Modules\Payments\Contracts\DiscountWish;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\StartedPayment;
use App\Modules\Perks\Models\BionicCustomer;
use App\Modules\Perks\Models\BionicLink;
use App\Modules\Perks\Models\Coupon;
use App\Modules\Perks\Models\LoyaltyStatus;
use App\Modules\Perks\Models\LoyaltyTier;
use App\Modules\Perks\Models\PerkReturn;
use App\Modules\Perks\Models\PerkTier;
use App\Modules\Perks\Models\TokenLot;
use Illuminate\Support\Facades\DB;

/**
 * Steps, coupons and tokens for the tests of WP-14, on top of PayFixtures. The clock of those tests stands in January 2027 and the database
 * asks its own, so everything made here is on for years around both.
 */
final class PerkFixtures
{
    public const string FROM = '2026-01-01 00:00:00+00';

    public const string UNTIL = '2040-01-01 00:00:00+00';

    /** @param array<string, mixed> $with */
    public static function coupon(array $with = []): Coupon
    {
        return Coupon::factory()->create(['code' => 'WELCOME50', 'valid_from' => self::FROM, 'valid_to' => self::UNTIL, ...$with]);
    }

    public static function tokens(string $userId, int $tokens, string $until = self::UNTIL): TokenLot
    {
        return TokenLot::factory()->create(['user_id' => $userId, 'amount' => $tokens, 'expires_at' => $until]);
    }

    /** @param array<string, mixed> $with */
    public static function loyalty(string $userId, int $bp = 1000, array $with = []): LoyaltyTier
    {
        $tier = LoyaltyTier::factory()->create(['discount_bp' => $bp, 'valid_from' => self::FROM, ...$with]);
        LoyaltyStatus::factory()->create(['user_id' => $userId, 'tier_id' => $tier->id]);

        return $tier;
    }

    /** @param array<string, mixed> $with */
    public static function shop(User $user, int $bp = 1000, array $with = [], ?string $importedAt = null): PerkTier
    {
        $tier = PerkTier::factory()->create(['discount_bp' => $bp, ...$with]);
        $customer = BionicCustomer::factory()->create(['perk_tier_key' => $tier->key, ...($importedAt === null ? [] : ['imported_at' => $importedAt])]);
        BionicLink::factory()->create(['user_id' => $user->id, 'bionic_customer_id' => $customer->id]);

        return $tier;
    }

    public static function quote(string $payerId, string $personId, ?string $doctorId = null, int $listTaka = 500, ?string $code = null, int $tokenTaka = 0, string $purpose = 'booking'): Discount
    {
        app()->forgetScopedInstances();

        return app(Discounts::class)->quote(new DiscountedBasket(null, $payerId, $personId, $purpose, $listTaka, $doctorId), new DiscountWish($code, $tokenTaka));
    }

    public static function start(User $user, string $bookingId, int $shown, ?string $code = null, int $tokenTaka = 0, bool $useWallet = false): StartedPayment
    {
        app()->forgetScopedInstances();
        $started = app(StartPayment::class)->handle($user, 'booking', $bookingId, $useWallet, $shown, wish: new DiscountWish($code, $tokenTaka));
        PayFixtures::commitChecks();

        return $started;
    }

    /** Started, paid at the bank and settled. */
    public static function paid(User $user, string $bookingId, int $shown, ?string $code = null, int $tokenTaka = 0, bool $useWallet = false): Payment
    {
        $started = self::start($user, $bookingId, $shown, $code, $tokenTaka, $useWallet);
        PayFixtures::press((string) $started->paymentId);
        $payment = PayFixtures::check((string) $started->paymentId);
        PayFixtures::commitChecks();

        return $payment;
    }

    /**
     * Every balance of the token book: all logins together.
     *
     * @return array<string, int> T1000 (issued), T2000 (with people), T3000 (redeemed), T3100 (ended)
     */
    public static function tokenBook(): array
    {
        $tokens = [];
        foreach (DB::table('ledger_balances as b')->join('ledger_accounts as a', 'a.id', '=', 'b.account_id')->where('a.book', 'reward_tokens')->orderBy('a.code')->get(['a.code', 'b.balance']) as $row) {
            $tokens[substr($row->code, 0, 5)] = ($tokens[substr($row->code, 0, 5)] ?? 0) + (int) $row->balance;
        }

        return array_filter($tokens);
    }

    /** @return array{shop: int, loyalty: int, coupon: int, tokens: int, wallet: int, card: int} of the only basket, or of this one */
    public static function parts(?string $id = null): array
    {
        $basket = $id === null ? Checkout::query()->sole() : Checkout::query()->findOrFail($id);

        return ['shop' => $basket->perk_discount_taka, 'loyalty' => $basket->loyalty_discount_taka, 'coupon' => $basket->coupon_discount_taka, 'tokens' => $basket->token_discount_taka,
            'wallet' => $basket->wallet_used_taka, 'card' => $basket->total_taka];
    }

    /** @return list<array{0: string, 1: int, 2: int, 3: int}> what came back: kind, step, coupon, tokens in taka */
    public static function returned(): array
    {
        return array_values(PerkReturn::query()->orderBy('id')->get()->map(static fn (PerkReturn $one): array => [$one->kind, $one->tier_taka, $one->coupon_taka, $one->token_taka])->all());
    }

    /** @return array<string, int> open, let_go, returned: the uses of all coupons */
    public static function uses(): array
    {
        return DB::table('coupon_redemptions')->selectRaw("coalesce(reversed_as, 'open') AS how, count(*) AS n")->groupBy('how')->orderBy('how')->pluck('n', 'how')->map(static fn (mixed $n): int => (int) $n)->all();
    }

    /** @return array<string, int> open, let_go, spent: tokens put aside */
    public static function holds(): array
    {
        return DB::table('token_holds')->selectRaw("coalesce(closed_as, 'open') AS how, sum(tokens) AS n")->groupBy('how')->orderBy('how')->pluck('n', 'how')->map(static fn (mixed $n): int => (int) $n)->all();
    }
}
