<?php

declare(strict_types=1);

use App\Core\Ledger\Book;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\JournalLine;
use App\Core\Ledger\LedgerPoster;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\Booking;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Slot;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Perks\Models\Coupon;
use App\Modules\Perks\Models\LoyaltyTier;
use App\Modules\Perks\Models\PerkTier;
use App\Modules\Perks\Models\TokenLot;
use Database\Factories\Perks\LoyaltyTierFactory;
use Database\Factories\Perks\PerkTierFactory;
use Database\Factories\Perks\TokenLotFactory;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\DatabaseHardening;

/*
 * The database rules of WP-14a's four migrations (plan-WP-14 "Database first", holes V1 to V5 and V8): discounts are put aside while a
 * payment runs, what comes back stands in one row, two people for what we give away, and the way back. Deferred checks fire at COMMIT;
 * RefreshDatabase never commits, so they run with SET CONSTRAINTS ALL IMMEDIATE. Two at the same moment: Wp14PerksRaceTest.
 */

/** Oldest first; a rollback takes them from the end. */
const WP14A_MIGRATIONS = [
    '2026_12_30_014000_put_discounts_aside',
    '2026_12_30_014005_create_perk_returns',
    '2026_12_30_014010_two_people_for_coupons_and_steps',
    '2026_12_30_014015_create_perk_credits',
    '2026_12_31_014020_let_consults_and_invites_earn',
    '2026_12_31_014025_let_sample_tokens_go',
];

/** 22a and 14c stand on top: they add their own words to the same lists, so they go first and come back last; 22b stands on 22a. */
const WP14A_ON_TOP = ['2026_12_30_022000_extend_service_orders', '2026_12_31_014030_two_people_for_earn_rules', '2026_12_31_022010_answer_of_a_pharmacy',
    '2026_12_31_022015_add_sample_door_to_service_orders', '2026_12_31_026044_add_the_indexes_of_the_order_lists'];

beforeEach(fn () => $this->seed(SettingDefinitionSeeder::class));

/** $write and then the checks of COMMIT; afterwards they are deferred again. */
function wp14_commit(Closure $write): mixed
{
    return DB::transaction(function () use ($write): mixed {
        $value = $write();
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');

        return $value;
    });
}

function wp14_accepts(Closure $write): void
{
    schemaAccepts(fn () => wp14_commit($write));
}

function wp14_refuses(Closure $write, string $message): void
{
    schemaRefuses(fn () => wp14_commit($write), $message);
}

function wp14_lot(int $tokens = 2400, array $more = []): TokenLot
{
    return TokenLot::factory()->create(['amount' => $tokens, ...$more]);
}

function wp14_offer(array $more = []): Coupon
{
    return Coupon::factory()->create(['value_taka' => 400, 'max_uses' => 5, ...$more]);
}

function wp14_use(Checkout $basket, Coupon $coupon, int $taka): string
{
    return (string) DB::table('coupon_redemptions')->insertGetId(['coupon_id' => $coupon->id, 'user_id' => $basket->payer_user_id, 'checkout_id' => $basket->id,
        'discount_taka' => $taka, 'redeemed_at' => DB::raw('now()')]);
}

/** A basket of 500 taka at the bank, with its coupon and its tokens put aside. */
function wp14_basket(int $coupon = 0, int $tokens = 0, ?TokenLot $lot = null, ?Coupon $offer = null, array $more = []): Checkout
{
    return wp14_commit(function () use ($coupon, $tokens, $lot, $offer, $more): Checkout {
        $basket = Checkout::factory()->create(['payer_user_id' => $lot->user_id ?? User::factory()->create()->id, 'coupon_discount_taka' => $coupon,
            'token_discount_taka' => $tokens, 'tokens_per_taka_snapshot' => $tokens > 0 ? 120 : null, 'tokens_spent' => $tokens * 120,
            'total_taka' => 500 - $coupon - $tokens, 'status' => 'awaiting_payment', ...$more]);
        if ($coupon > 0) {
            wp14_use($basket, $offer ?? wp14_offer(), $coupon);
        }
        if ($tokens > 0) {
            DB::table('token_holds')->insert(['checkout_id' => $basket->id, 'lot_id' => $lot?->id, 'tokens' => $tokens * 120]);
        }

        return $basket;
    });
}

/** The bank (or nobody, for 0 taka) has paid: the basket is settled and the tokens that were put aside are spent. */
function wp14_settle(Checkout $basket): void
{
    if ($basket->total_taka > 0 && ! Payment::query()->where('checkout_id', $basket->id)->exists()) {
        Payment::factory()->paid()->create(['checkout_id' => $basket->id, 'amount_taka' => $basket->total_taka]);
    }
    Checkout::query()->whereKey($basket->id)->update(['status' => $basket->total_taka > 0 ? 'paid' : 'free', 'money_paid_taka' => $basket->total_taka]);
    foreach (DB::table('token_holds')->where('checkout_id', $basket->id)->whereNull('closed_at')->get() as $hold) {
        DB::table('token_holds')->where('id', $hold->id)->update(['closed_as' => 'spent']);
        DB::table('token_lots')->where('id', $hold->lot_id)->decrement('remaining', $hold->tokens);
    }
    if ($basket->tokens_spent > 0) {
        app(LedgerPoster::class)->post(Book::RewardTokens, EntryKind::CheckoutSettled, 'checkout', $basket->id, [
            JournalLine::debit(TokenLotFactory::account('T2000-user-tokens', $basket->payer_user_id), $basket->tokens_spent),
            JournalLine::credit(TokenLotFactory::account('T3000-tokens-redeemed'), $basket->tokens_spent),
        ]);
    }
}

function wp14_let_go(Checkout $basket, string $status = 'open'): void
{
    DB::table('token_holds')->where('checkout_id', $basket->id)->whereNull('closed_at')->update(['closed_as' => 'let_go']);
    Checkout::query()->whereKey($basket->id)->update(['status' => $status]);
    DB::table('coupon_redemptions')->where('checkout_id', $basket->id)->whereNull('reversed_at')->update(['reversed_at' => DB::raw('clock_timestamp()'), 'reversed_as' => 'let_go']);
}

/** What came back of the discounts of a basket: one row, and one lot for the tokens. */
function wp14_return(Checkout $basket, int $coupon = 0, int $tokenTaka = 0, array $more = [], ?int $lotOf = null): string
{
    $id = (string) Str::uuid7();
    DB::table('perk_returns')->insert(['id' => $id, 'checkout_id' => $basket->id, 'kind' => 'rule', 'cause_ref' => (string) Str::uuid7(), 'coupon_taka' => $coupon,
        'token_taka' => $tokenTaka, 'tokens' => $tokenTaka * 120, ...$more]);
    if (($lotOf ??= $tokenTaka * 120) > 0) {
        wp14_lot_of($basket->payer_user_id, $lotOf, 'perk_return', $id);
    }

    return $id;
}

function wp14_lot_of(string $userId, int $tokens, string $source, string $sourceId): TokenLot
{
    return TokenLot::factory()->create(['user_id' => $userId, 'amount' => $tokens, 'source' => 'refund_reissue', 'shop_order_ref' => null,
        'earned_entry_id' => TokenLotFactory::earn($userId, $tokens, EntryKind::Refund, $source, $sourceId)]);
}

/** Somebody is asked, and (with $decides) a second person says yes. */
function wp14_ask(string $kind, string $subject, int $taka, string $asks, ?string $decides = null, string $answer = 'approved'): string
{
    $id = (string) Str::uuid7();
    DB::table('money_approvals')->insert(['id' => $id, 'kind' => $kind, 'subject_id' => $subject, 'amount_taka' => $taka, 'reason' => 'because of the winter offer',
        'payload_hash' => DB::raw("sha256('x')"), 'requested_by' => $asks, 'expires_at' => now()->addDays(7)]);
    if ($decides !== null) {
        DB::table('money_approvals')->where('id', $id)->update(['status' => $answer, 'decided_by' => $decides]);
    }

    return $id;
}

describe('tokens are put aside while a payment runs (V1, V2)', function (): void {
    it('never puts the same tokens on two baskets', function (): void {
        $lot = wp14_lot(4800);
        wp14_basket(tokens: 20, lot: $lot);

        wp14_refuses(fn () => wp14_basket(tokens: 21, lot: $lot), 'are put aside already');
        wp14_accepts(fn () => wp14_basket(tokens: 20, lot: $lot));
    });

    it('takes only tokens of the payer, and only for a basket that is not settled', function (): void {
        wp14_refuses(fn () => wp14_basket(tokens: 20, lot: wp14_lot(), more: ['payer_user_id' => User::factory()->create()->id]), 'is not of the payer');

        $lot = wp14_lot(4800);
        wp14_commit(fn () => wp14_settle($basket = wp14_basket(tokens: 20, lot: $lot)));
        wp14_refuses(fn () => DB::table('token_holds')->insert(['checkout_id' => DB::table('token_holds')->value('checkout_id'), 'lot_id' => $lot->id, 'tokens' => 1]),
            'or the basket is paid');
    });

    it('wants exactly the tokens of the basket put aside while it is at the bank', function (): void {
        wp14_refuses(fn () => Checkout::factory()->create(['token_discount_taka' => 20, 'tokens_per_taka_snapshot' => 120, 'tokens_spent' => 2400, 'total_taka' => 480,
            'status' => 'awaiting_payment']), 'but 0 are put aside and 0 are spent');

        $basket = wp14_basket(tokens: 20, lot: wp14_lot());
        wp14_refuses(fn () => Checkout::query()->whereKey($basket->id)->update(['status' => 'open']), 'but 2400 are put aside');
        wp14_accepts(fn () => wp14_let_go($basket));
    });

    it('spends them when the money comes, and shrinks a lot by nothing else', function (): void {
        $lot = wp14_lot(6000);
        $basket = wp14_basket(tokens: 20, lot: $lot);

        wp14_refuses(fn () => DB::table('token_lots')->where('id', $lot->id)->update(['remaining' => 0]), 'shrinks only by what was put aside');
        wp14_accepts(fn () => wp14_settle($basket));
        wp14_refuses(fn () => DB::table('token_lots')->where('id', $lot->id)->update(['remaining' => 1200]), 'shrinks only by what was put aside');
        expect($lot->refresh()->remaining)->toBe(3600);

        wp14_accepts(fn () => wp14_settle(wp14_basket(tokens: 30, lot: $lot)));
        expect($lot->refresh()->remaining)->toBe(0);
    });

    it('spends after the last day what was put aside in time, and ends only what is free', function (): void {
        $lot = wp14_lot(6000);
        $basket = wp14_basket(tokens: 20, lot: $lot);
        // The day goes by: expires_at is frozen, so the row is moved without its guard.
        DB::statement('SET LOCAL session_replication_role = replica');
        DB::table('token_lots')->where('id', $lot->id)->update(['expires_at' => DB::raw("now() - interval '1 minute'")]);
        DB::statement('SET LOCAL session_replication_role = origin');
        $end = function () use ($lot): void {
            $left = (int) DB::table('token_lots')->where('id', $lot->id)->value('remaining');
            DB::table('token_lots')->where('id', $lot->id)->update(['remaining' => 0, 'expired_tokens' => $left]);
            app(LedgerPoster::class)->post(Book::RewardTokens, EntryKind::TokenExpire, 'token_lot', $lot->id, [
                JournalLine::debit(TokenLotFactory::account('T2000-user-tokens', $lot->user_id), $left),
                JournalLine::credit(TokenLotFactory::account('T3100-tokens-expired'), $left),
            ]);
        };

        wp14_refuses(fn () => wp14_basket(tokens: 1, lot: $lot), 'has ended');
        wp14_refuses($end, 'it cannot end now');
        wp14_accepts(fn () => wp14_settle($basket));
        wp14_accepts($end);
    });

    it('closes a hold once, keeps it for ever, and lets it be born open', function (): void {
        $lot = wp14_lot();
        $basket = wp14_basket(tokens: 20, lot: $lot);
        $hold = fn () => DB::table('token_holds')->where('checkout_id', $basket->id);

        schemaRefuses(fn () => $hold()->update(['tokens' => 1200]), 'it is only closed, once');
        schemaRefuses(fn () => $hold()->update(['closed_as' => 'lost']), 'token_holds_closed_check');
        schemaRefuses(fn () => $hold()->delete(), 'token_holds');
        schemaRefuses(fn () => DB::statement('TRUNCATE token_holds'), 'token_holds');
        wp14_commit(fn () => wp14_let_go($basket));
        schemaRefuses(fn () => $hold()->update(['closed_as' => null, 'closed_at' => null]), 'it is only closed, once');
        schemaRefuses(fn () => DB::table('token_holds')->insert(['checkout_id' => $basket->id, 'lot_id' => $lot->id, 'tokens' => 1, 'closed_as' => 'spent']), 'born open');
        schemaRefuses(fn () => DB::table('token_holds')->insert(['checkout_id' => $basket->id, 'lot_id' => $lot->id, 'tokens' => 0]), 'token_holds_tokens_check');
    });
});

describe('a coupon use lives with the attempt (V3, V4)', function (): void {
    it('is free again when the attempt comes to nothing, and can be taken again on the same basket', function (): void {
        $offer = wp14_offer(['max_uses' => 1]);
        $basket = wp14_basket(coupon: 50, offer: $offer);

        wp14_refuses(fn () => Checkout::query()->whereKey($basket->id)->update(['status' => 'expired']), 'its coupon uses sum to 50');
        wp14_accepts(fn () => wp14_let_go($basket));
        wp14_refuses(fn () => wp14_use($basket, $offer, 50), 'its coupon uses sum to 50'); // the basket is open: nothing is put aside
        wp14_accepts(function () use ($basket, $offer): void {
            Checkout::query()->whereKey($basket->id)->update(['status' => 'awaiting_payment']);
            wp14_use($basket, $offer, 50);
        });
    });

    it('is taken again for money that comes late', function (): void {
        $offer = wp14_offer(['max_uses' => 1]);
        $basket = wp14_basket(coupon: 50, offer: $offer);
        wp14_commit(fn () => wp14_let_go($basket, 'expired'));

        wp14_refuses(fn () => wp14_settle($basket), 'its coupon uses sum to 0');
        wp14_accepts(function () use ($basket, $offer): void {
            wp14_use($basket, $offer, 50);
            wp14_settle($basket);
        });
    });

    it('comes back from a paid basket only when the whole discount did', function (): void {
        $offer = wp14_offer(['max_uses' => 1]);
        $basket = wp14_basket(coupon: 50, offer: $offer);
        wp14_commit(fn () => wp14_settle($basket));
        $free = fn (string $as): int => DB::table('coupon_redemptions')->where('checkout_id', $basket->id)->update(['reversed_at' => DB::raw('clock_timestamp()'), 'reversed_as' => $as]);

        wp14_refuses(fn () => $free('let_go'), 'comes back only when everything is given back');
        wp14_commit(fn () => wp14_return($basket, coupon: 25));
        wp14_refuses(fn () => $free('returned'), 'a part of its discount still stands');
        wp14_accepts(function () use ($basket, $free): void {
            wp14_return($basket, coupon: 25);
            $free('returned');
        });
        wp14_accepts(fn () => wp14_basket(coupon: 50, offer: $offer));
    });

    it('stands once on a basket, and says how it came back', function (): void {
        $offer = wp14_offer(['max_uses_per_user' => 5]);
        $basket = wp14_basket(coupon: 50, offer: $offer);

        schemaRefuses(fn () => wp14_use($basket, $offer, 50), 'coupon_redemptions_one_live_per_checkout_unique');
        schemaRefuses(fn () => DB::table('coupon_redemptions')->where('checkout_id', $basket->id)->update(['reversed_at' => DB::raw('clock_timestamp()')]),
            'coupon_redemptions_reversed_as_check');
    });

    it('keeps the terms of a coupon that somebody has used', function (array $change): void {
        $offer = wp14_offer(['max_uses_per_user' => 2]);
        wp14_basket(coupon: 50, offer: $offer);

        schemaRefuses(fn () => $offer->refresh()->update($change), 'its terms do not change');
    })->with([
        'worth something else' => [['value_taka' => 399]],
        'a percent coupon now' => [['kind' => 'percent', 'value_taka' => null, 'value_bp' => 10000, 'max_discount_taka' => 400]],
        'fewer uses' => [['max_uses' => 4]],
        'more for one person' => [['max_uses_per_user' => 3]],
        'another word' => [['code' => 'FRIENDS']],
        'for packages too' => [['applies_to' => ['booking', 'package']]],
    ]);

    it('may end sooner and be switched off, and may change as it likes before its first use', function (): void {
        $offer = wp14_offer();
        schemaAccepts(fn () => $offer->refresh()->update(['value_taka' => 300, 'code' => 'FRIENDS']));
        wp14_basket(coupon: 50, offer: $offer);
        schemaAccepts(fn () => $offer->refresh()->update(['is_active' => false, 'valid_to' => now()]));
    });
});

describe('what comes back of our discounts stands in one row (V5)', function (): void {
    it('gives tokens back for a consult that nobody paid a taka for, in halves', function (): void {
        $basket = wp14_basket(coupon: 300, tokens: 200, lot: wp14_lot(24000));
        wp14_commit(fn () => wp14_settle($basket));

        wp14_accepts(fn () => wp14_return($basket, coupon: 150, tokenTaka: 100));
        wp14_refuses(fn () => wp14_return($basket, tokenTaka: 101), 'more than its discounts');
        wp14_refuses(fn () => wp14_return($basket, coupon: 151), 'more than its discounts');
        wp14_refuses(fn () => wp14_return($basket, more: ['tier_taka' => 1]), 'more than its discounts');
        wp14_accepts(fn () => wp14_return($basket, coupon: 150, tokenTaka: 100));
        expect((int) TokenLot::query()->where('source', 'refund_reissue')->sum('amount'))->toBe(24000);
    });

    it('wants one lot for exactly the tokens, at the value they had', function (): void {
        $basket = wp14_basket(tokens: 20, lot: wp14_lot());
        wp14_commit(fn () => wp14_settle($basket));

        wp14_refuses(fn () => wp14_return($basket, tokenTaka: 10, lotOf: 2400), '1200 tokens come back, but there is no lot for them');
        wp14_refuses(fn () => wp14_return($basket, tokenTaka: 10, lotOf: 0), 'there is no lot for them');
        wp14_refuses(fn () => wp14_return($basket, tokenTaka: 10, more: ['tokens' => 600], lotOf: 600), 'one taka was 120 tokens there');
        wp14_refuses(fn () => wp14_lot_of($basket->payer_user_id, 1200, 'perk_return', (string) Str::uuid7()), 'its entry is not a return of 1200 tokens');
        wp14_refuses(fn () => wp14_lot_of($basket->payer_user_id, 1200, 'refund', (string) Str::uuid7()), 'its entry is not a return of 1200 tokens');
    });

    it('counts a cause once, only for a settled basket, and is only added', function (): void {
        $basket = wp14_basket(coupon: 50);
        wp14_refuses(fn () => wp14_return($basket, coupon: 10), 'is awaiting_payment');
        wp14_commit(fn () => wp14_settle($basket));
        $cause = (string) Str::uuid7();
        wp14_commit(fn () => wp14_return($basket, coupon: 10, more: ['cause_ref' => $cause]));

        wp14_refuses(fn () => wp14_return($basket, coupon: 10, more: ['cause_ref' => $cause]), 'perk_returns_cause_unique');
        schemaRefuses(fn () => DB::table('perk_returns')->update(['coupon_taka' => 1]), 'a row is only added');
        schemaRefuses(fn () => DB::table('perk_returns')->delete(), 'table perk_returns: DELETE refused');
        schemaRefuses(fn () => DB::statement('TRUNCATE perk_returns'), 'perk_returns');
        wp14_refuses(fn () => wp14_return($basket, more: ['coupon_taka' => 0]), 'perk_returns_amounts_check');
    });

    it('names a refund of its own basket only, and the refund itself carries no perk numbers any more', function (): void {
        $basket = wp14_basket(coupon: 50);
        $payment = Payment::factory()->paid()->create(['checkout_id' => $basket->id, 'amount_taka' => 450]);
        wp14_commit(fn () => wp14_settle($basket));
        $refund = fn (array $more = []): Refund => Refund::factory()->create(['checkout_id' => $basket->id, 'payment_id' => $payment->id, 'amount_taka' => 10, 'cash_taka' => 10, ...$more]);

        wp14_accepts(fn () => wp14_return($basket, coupon: 10, more: ['refund_id' => $refund()->id]));
        wp14_refuses(fn () => wp14_return($basket, coupon: 10, more: ['refund_id' => Refund::factory()->create()->id]), 'is not one of basket');
        schemaRefuses(fn () => $refund(['coupon_released_taka' => 1]), 'refunds_no_perk_numbers_check');
        schemaRefuses(fn () => $refund(['token_released_taka' => 1]), 'refunds_no_perk_numbers_check');
    });
});

describe('the shop step stands on the basket (V8)', function (): void {
    it('gives a shop discount only with the step that allows it', function (): void {
        $tier = PerkTier::factory()->create(['discount_bp' => 1000, 'max_discount_taka' => 40]);
        $basket = fn (int $taka, ?string $of, array $more = []): Checkout => Checkout::factory()->create(['perk_discount_taka' => $taka, 'perk_tier_id' => $of,
            'total_taka' => ($more['subtotal_taka'] ?? 500) - $taka, ...$more]);

        schemaRefuses(fn () => $basket(40, null), 'checkouts_perk_tier_check');
        schemaRefuses(fn () => $basket(41, $tier->id), 'does not give 41 taka');
        schemaRefuses(fn () => $basket(32, $tier->id, ['subtotal_taka' => 314]), 'does not give 32 taka');
        schemaAccepts(fn () => $basket(32, $tier->id, ['subtotal_taka' => 315])); // 31.5 rounds up
        schemaAccepts(fn () => $basket(40, $tier->id));
        schemaRefuses(fn () => $basket(40, PerkTier::factory()->create(['applies_to' => ['package']])->id), 'does not give 40 taka');
        schemaRefuses(fn () => $basket(40, PerkTier::factory()->create(['is_active' => false])->id), 'does not give 40 taka');
    });

    it('stays as it was when the basket is settled', function (): void {
        $tier = PerkTier::factory()->create();
        $basket = Checkout::factory()->create(['perk_discount_taka' => 25, 'perk_tier_id' => $tier->id, 'total_taka' => 475]);
        Checkout::query()->whereKey($basket->id)->update(['status' => 'paid', 'money_paid_taka' => 475]);

        schemaRefuses(fn () => Checkout::query()->whereKey($basket->id)->update(['perk_tier_id' => PerkTier::factory()->create()->id]), 'its tier does not change');
        // The step may be switched off afterwards; the basket can still give money back.
        $tier->update(['is_active' => false]);
        schemaAccepts(fn () => Checkout::query()->whereKey($basket->id)->update(['status' => 'partially_refunded', 'refunded_taka' => 100]));
    });
});

describe('nobody pays with a coupon or tokens at themselves', function (): void {
    it('refuses both at a doctor who is the payer or the patient, also by phone number', function (string $who): void {
        $patientLogin = User::factory()->withPhone()->create();
        $doctor = Doctor::factory()->create();
        $doctorLogin = User::query()->findOrFail($doctor->user_id);
        $person = Person::factory()->create(['user_id' => $patientLogin->id]);
        if ($who === 'the same phone') {
            DB::update('UPDATE users SET (phone_enc, phone_hash) = (SELECT phone_enc, phone_hash FROM users WHERE id = ?) WHERE id = ?', [$patientLogin->id, $doctorLogin->id]);
        }
        $payer = $who === 'the payer' ? $doctorLogin->id : $patientLogin->id;
        $booking = Booking::factory()->create(['slot_id' => Slot::factory()->create(['doctor_id' => $doctor->id])->id, 'person_id' => $person->id, 'booked_by_user_id' => $patientLogin->id]);
        $lot = wp14_lot(more: ['user_id' => $payer]);
        $more = ['payer_user_id' => $payer, 'person_id' => $person->id, 'purpose_type' => 'booking', 'purpose_id' => $booking->id];

        wp14_refuses(fn () => wp14_basket(coupon: 50, more: $more), 'payer or patient is the doctor');
        wp14_refuses(fn () => wp14_basket(tokens: 20, lot: $lot, more: $more), 'payer or patient is the doctor');
        wp14_accepts(fn () => wp14_basket(more: $more));
    })->with(['the payer', 'the same phone']);
});

describe('two people for what we give away', function (): void {
    it('lets one person switch on coupons of 2,000 taka in 30 days, all together', function (): void {
        $by = User::factory()->create()->id;
        $offer = fn (array $more = []): Coupon => Coupon::factory()->create(['value_taka' => 500, 'max_uses' => 4, 'created_by' => $by, ...$more]);
        $first = $offer();

        schemaRefuses(fn () => $offer(['value_taka' => 50, 'max_uses' => 1]), 'in 30 days 2050');
        $first->update(['is_active' => false]);
        schemaRefuses(fn () => $offer(), 'in 30 days 4000');
        schemaRefuses(fn () => Coupon::factory()->create(['value_taka' => 500, 'max_uses' => 4, 'switched_on_by' => $by]), 'in 30 days 4000');
        // The day and the name cannot be written over by hand.
        DB::table('coupons')->where('id', $first->id)->update(['switched_on_at' => now()->subYear(), 'switched_on_by' => null]);
        schemaRefuses(fn () => $offer(), 'in 30 days 4000');
        schemaAccepts(fn () => $offer(['is_active' => false]));
    });

    it('leaves a coupon out of the sum of one person only while the yes covers what it costs now', function (): void {
        [$asks, $agrees] = User::factory()->count(2)->create()->modelKeys();
        [$first, $second] = [wp14_offer(['value_taka' => 50, 'max_uses' => 2, 'created_by' => $asks]), wp14_offer(['value_taka' => 50, 'max_uses' => 2, 'created_by' => $asks])];
        foreach ([$first, $second] as $offer) {
            wp14_ask('coupon_cost', $offer->id, 100, $asks, $agrees);
        }

        schemaAccepts(fn () => $first->refresh()->update(['max_uses' => 38]));
        schemaRefuses(fn () => $second->refresh()->update(['max_uses' => 38]), 'can cost 1900 taka, with the others of this person in 30 days 3800');
        wp14_ask('coupon_cost', $second->id, 1900, $asks, $agrees);
        schemaAccepts(fn () => $second->refresh()->update(['max_uses' => 38]));
    });

    it('wants a number of uses, and a largest sum for a percent coupon', function (): void {
        schemaRefuses(fn () => Coupon::factory()->create(['max_uses' => null]), 'it needs a number of uses');
        schemaRefuses(fn () => Coupon::factory()->percent(10000)->create(['max_uses' => 5, 'max_discount_taka' => null]), 'it needs a number of uses');
    });

    it('switches a dear coupon on after a second person agreed to its cost', function (): void {
        [$asks, $agrees] = User::factory()->count(2)->create()->modelKeys();
        $offer = Coupon::factory()->create(['max_uses' => 100, 'is_active' => false]);

        schemaRefuses(fn () => $offer->refresh()->update(['is_active' => true]), 'can cost 5000 taka');
        schemaRefuses(fn () => wp14_ask('coupon_cost', $offer->id, 5000, $asks, $asks), 'money_approvals');
        wp14_ask('coupon_cost', $offer->id, 5000, $asks, $agrees);
        schemaRefuses(fn () => $offer->refresh()->update(['value_taka' => 1000, 'max_uses' => 5, 'is_active' => true]), 'its terms do not change');
        schemaAccepts(fn () => $offer->refresh()->update(['is_active' => true]));
        schemaRefuses(fn () => $offer->refresh()->update(['max_uses' => 200]), 'can cost 10000 taka');
        schemaAccepts(function () use ($offer): void {
            $offer->refresh()->update(['is_active' => false]);
            $offer->refresh()->update(['is_active' => true]);
        });
    });

    it('keeps the terms while somebody is asked, and frees them after a no', function (): void {
        [$asks, $agrees] = User::factory()->count(2)->create()->modelKeys();
        $offer = Coupon::factory()->create(['max_uses' => 100, 'is_active' => false]);
        $request = wp14_ask('coupon_cost', $offer->id, 5000, $asks);

        schemaRefuses(fn () => $offer->refresh()->update(['value_taka' => 1000, 'max_uses' => 5]), 'its terms do not change');
        DB::table('money_approvals')->where('id', $request)->update(['status' => 'refused', 'decided_by' => $agrees]);
        schemaAccepts(fn () => $offer->refresh()->update(['value_taka' => 60]));
        schemaRefuses(fn () => wp14_ask('coupon_cost', (string) Str::uuid7(), 5000, $asks), 'is not there');
    });

    it('switches a step or a shop tier on, and lets it give more, only with a yes to exactly these terms', function (string $model, string $factory, array $counts): void {
        $terms = ['discount_bp' => 1000, 'max_discount_taka' => 100, 'applies_to' => ['booking'], ...$counts];
        $step = $model::factory()->create(['is_active' => false, ...$terms]);
        $change = fn (array $values): int => DB::table($step->getTable())->where('id', $step->id)->update($values);
        $agree = fn (array $more = []) => $factory::agree($step->getTable(), $step->id, [...$terms, ...$more]);
        $needs = 'a second person must agree to these terms';

        schemaRefuses(fn () => $change(['is_active' => true]), $needs);
        schemaRefuses(function () use ($agree, $change): void {
            $agree(['discount_bp' => 300]);
            $change(['is_active' => true]);
        }, $needs);
        schemaAccepts(function () use ($agree, $change): void {
            $agree();
            $change(['is_active' => true]);
        });
        // The terms of a loyalty step never change at all: another term is another step (001710).
        $isLoyalty = $model === LoyaltyTier::class;
        foreach ([['discount_bp' => 1100], ['max_discount_taka' => 101], ['max_discount_taka' => null], ['applies_to' => '{booking,package}']] as $more) {
            schemaRefuses(fn () => $change($more), $isLoyalty ? 'its terms never change' : $needs);
        }
        schemaAccepts(fn () => $change(['name_en' => 'Regular', ...($isLoyalty ? [] : ['discount_bp' => 500, 'max_discount_taka' => 50])]));
        schemaAccepts(fn () => $change(['is_active' => false]));
        schemaRefuses(fn () => DB::table($step->getTable())->insert([...collect((array) DB::table($step->getTable())->where('id', $step->id)->first())
            ->except(['id'])->all(), 'key' => 'born_on', 'is_active' => true]), $needs);
    })->with([
        'shop tier' => [PerkTier::class, PerkTierFactory::class, []],
        'loyalty step' => [LoyaltyTier::class, LoyaltyTierFactory::class, ['measure' => 'spend_taka', 'threshold' => 5000]],
    ]);

    it('asks again when a loyalty step that has ended gets a later end', function (): void {
        $step = LoyaltyTier::factory()->create(['valid_from' => now()->subDays(3), 'valid_to' => now()->subDay(), 'is_active' => false]);
        $change = fn (array $values): int => DB::table('loyalty_tiers')->where('id', $step->id)->update($values);

        schemaAccepts(fn () => $change(['is_active' => true]));
        schemaRefuses(fn () => $change(['valid_to' => now()->addYear()]), 'a second person must agree to these terms');
    });

    it('asks a second person for the settings that make tokens out of nothing', function (string $key): void {
        schemaRefuses(fn () => DB::table('setting_changes')->insert(['key' => $key, 'scope_type' => 'global', 'action' => 'set', 'new_value' => '1', 'version' => 1,
            'effective_from' => DB::raw('now()'), 'changed_at' => DB::raw('now()'), 'changed_by' => User::factory()->create()->id]), 'needs the agreement of a second person');
    })->with(['money.two_person_threshold_taka', 'tokens.per_taka', 'tokens.max_earn_bp', 'invite.reward_tokens', 'invite.reward_tokens_new_user']);
});

describe('the way back', function (): void {
    /** Everything a migration can leave behind: columns, rules, indexes, triggers, functions. */
    $schema = fn (): array => collect(DB::select(<<<'SQL'
        SELECT 'column '||c.relname||'.'||a.attname AS k, format_type(a.atttypid, a.atttypmod)||' '||a.attnotnull AS v
          FROM pg_attribute a JOIN pg_class c ON c.oid = a.attrelid AND c.relkind IN ('r','p') AND c.relnamespace = current_schema()::regnamespace
         WHERE a.attnum > 0 AND NOT a.attisdropped
        UNION ALL SELECT 'rule '||conrelid::regclass||'.'||conname, pg_get_constraintdef(oid) FROM pg_constraint WHERE connamespace = current_schema()::regnamespace AND conrelid <> 0
        UNION ALL SELECT 'index '||indexname, indexdef FROM pg_indexes WHERE schemaname = current_schema()
        UNION ALL SELECT 'trigger '||tgrelid::regclass||'.'||tgname, pg_get_triggerdef(oid) FROM pg_trigger WHERE NOT tgisinternal
        UNION ALL SELECT 'function '||p.oid::regprocedure, regexp_replace(pg_get_functiondef(p.oid), '\s+', ' ', 'g')
          FROM pg_proc p LEFT JOIN pg_depend x ON x.objid = p.oid AND x.deptype = 'e'
         WHERE p.pronamespace = current_schema()::regnamespace AND p.prokind = 'f' AND x.objid IS NULL
        SQL))->pluck('v', 'k')->sortKeys()->all();
    $go = function (string $way): void {
        $all = [...WP14A_MIGRATIONS, ...WP14A_ON_TOP];
        if ($way === 'down') {
            DatabaseHardening::off();
        }
        foreach ($way === 'up' ? $all : array_reverse($all) as $name) {
            (require database_path("migrations/{$name}.php"))->{$way}();
        }
        if ($way === 'up') {
            DatabaseHardening::on();
        }
    };

    it('goes down to what was there and up again to what is here', function () use ($schema, $go): void {
        $here = $schema();
        $go('down');
        expect(Schema::hasTable('token_holds'))->toBeFalse()->and(Schema::hasColumn('checkouts', 'perk_tier_id'))->toBeFalse();
        $before = $schema();
        $go('up');
        expect($schema())->toBe($here);
        $go('down');
        expect($schema())->toBe($before);
        $go('up');
    });

    it('counts what the old rules cannot read, and takes nothing away', function (Closure $make, int $migration, string $words): void {
        $make();
        schemaRefuses(fn () => (require database_path('migrations/'.WP14A_MIGRATIONS[$migration].'.php'))->down(), $words);
        expect(Schema::hasTable('token_holds'))->toBeTrue();
    })->with([
        'tokens put aside' => [fn () => wp14_basket(tokens: 20, lot: wp14_lot()), 0, '1 token holds'],
        'a coupon let go' => [fn () => wp14_commit(fn () => wp14_let_go(wp14_basket(coupon: 50))), 0, '1 coupon uses that were let go'],
        'a shop tier on a basket' => [fn () => Checkout::factory()->create(['perk_tier_id' => PerkTier::factory()->create()->id]), 0, '1 baskets with a shop tier'],
        'something that came back' => [function (): void {
            $basket = wp14_basket(coupon: 50);
            wp14_commit(fn () => wp14_settle($basket));
            wp14_commit(fn () => wp14_return($basket, coupon: 10));
        }, 1, '1 perk returns'],
        'an agreement to a step' => [fn () => PerkTier::factory()->create(), 2, '1 approvals of a coupon or a step'],
    ]);
});
