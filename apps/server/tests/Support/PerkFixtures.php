<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Calls\Models\Consult;
use App\Modules\Payments\Actions\Checkout\StartPayment;
use App\Modules\Payments\Contracts\ConsultFinal;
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
use App\Modules\Perks\Models\InviteRedemption;
use App\Modules\Perks\Models\LoyaltyStatus;
use App\Modules\Perks\Models\LoyaltyTier;
use App\Modules\Perks\Models\PerkCredit;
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
     * A consult that ended $daysAgo by the clock of the database, paid with money by $payer, and its waiting row. The counting asks both
     * clocks, so tests with this leave the clock alone.
     *
     * @param  array<string, mixed>  $basket  what happened to the basket since, written past the guards
     */
    public static function finished(User $payer, int $taka = 500, int $daysAgo = 8, array $basket = [], string $outcome = 'enough'): PerkCredit
    {
        $basketId = self::basketOfFinished($payer, $taka, $daysAgo, $outcome);
        app(ConsultFinal::class)->credit((string) Checkout::query()->findOrFail($basketId)->purpose_id);
        if ($basket !== []) {
            self::past('checkouts', $basketId, $basket);
        }

        return PerkCredit::query()->where('checkout_id', $basketId)->sole();
    }

    public static function basketOfFinished(User $payer, int $taka = 500, int $daysAgo = 8, string $outcome = 'enough'): string
    {
        $consult = Consult::factory()->inProgress()->create();
        self::past('consults', $consult->id, ['status' => 'ended', 'started_at' => DB::raw("now() - interval '{$daysAgo} days 10 minutes'"),
            'ended_at' => DB::raw("now() - interval '{$daysAgo} days'"), 'service_outcome' => $outcome]);
        $personId = (string) DB::table('bookings')->where('id', $consult->booking_id)->value('person_id');
        $row = Checkout::factory()->paid()->create(['person_id' => $personId, 'payer_user_id' => $payer->id, 'purpose_type' => 'booking', 'purpose_id' => $consult->booking_id,
            'subtotal_taka' => $taka, 'total_taka' => $taka]);
        Payment::factory()->paid()->create(['checkout_id' => $row->id, 'amount_taka' => $row->total_taka]);

        return $row->id;
    }

    /** The counted row of a basket, from the month before: the reason for tokens and invites that the database asks for (014020). */
    public static function counted(string $basketId, string $userId, int $tokens = 100, int $taka = 500): void
    {
        DB::statement('SET LOCAL session_replication_role = replica');
        DB::insert("INSERT INTO perk_credits (checkout_id, user_id, consult_ended_at, ready_at, state, base_taka, tokens, counted_at)
            SELECT ?, ?, day, day, 'counted', ?, ?, day FROM (SELECT now() - interval '32 days' AS day)", [$basketId, $userId, $taka, $tokens]);
        DB::statement('SET LOCAL session_replication_role = DEFAULT');
    }

    /** The invited friend had a consult that counts: the invite counts too, through the guards. */
    public static function inviteCounts(InviteRedemption $invite): InviteRedemption
    {
        $basket = Checkout::factory()->paid()->create(['payer_user_id' => $invite->invitee_user_id]);
        Payment::factory()->paid()->create(['checkout_id' => $basket->id, 'amount_taka' => $basket->total_taka]);
        self::counted($basket->id, $invite->invitee_user_id);
        $invite->refresh()->update(['qualified_at' => now(), 'qualified_checkout_id' => $basket->id]);

        return $invite->refresh();
    }

    /** Our application and the database both read the value: for the keys that ask a second person, and only for this test. */
    public static function default(string $key, int $value): void
    {
        DB::table('setting_definitions')->where('key', $key)->update(['default_value' => json_encode($value)]);
        app(SettingsService::class)->forget([$key]);
        app()->forgetScopedInstances();
    }

    /**
     * Writes past the guards of the database, for days that a test cannot wait for.
     *
     * @param  array<string, mixed>  $values
     */
    public static function past(string $table, string $id, array $values): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET LOCAL session_replication_role = replica');
        DB::table($table)->where('id', $id)->update($values);
        DB::statement('SET LOCAL session_replication_role = DEFAULT');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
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
