<?php

declare(strict_types=1);

use App\Core\Ledger\EntryKind;
use App\Models\User;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Models\Person;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Perks\Models\BionicCustomer;
use App\Modules\Perks\Models\BionicLink;
use App\Modules\Perks\Models\Coupon;
use App\Modules\Perks\Models\CouponRedemption;
use App\Modules\Perks\Models\CustomerType;
use App\Modules\Perks\Models\InviteCode;
use App\Modules\Perks\Models\InviteRedemption;
use App\Modules\Perks\Models\LoyaltyStatus;
use App\Modules\Perks\Models\LoyaltyTier;
use App\Modules\Perks\Models\PerkTier;
use App\Modules\Perks\Models\TokenEarnRule;
use App\Modules\Perks\Models\TokenLot;
use Carbon\CarbonImmutable;
use Database\Factories\Perks\BionicLinkFactory;
use Database\Factories\Perks\TokenLotFactory;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PerkFixtures as Perks;

/*
 * M14 Bionic perks (spec/02 section 15; plan-WP-05 decisions 5 to 9, 15 and review items R2, R4, R13, R19): what the
 * database itself refuses, one session. The token book cause checks (R1) are in TokenBookTest; the two-connection
 * races (coupon caps, double spend, lot consumption) in PerksConcurrencyTest.
 * Deferred checks (coupon sum, token book) fire at COMMIT; RefreshDatabase never commits, so these tests run them with
 * SET CONSTRAINTS ALL IMMEDIATE (repo CLAUDE.md), after the setup rows are in place.
 */

function perksCommitChecks(): void
{
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
}

/** Runs $write with the deferred checks deferred, fires them as COMMIT would, and leaves them deferred again. */
function perksRefusesAtCommit(Closure $write, string $message): void
{
    schemaRefuses(function () use ($write): void {
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        $write();
        perksCommitChecks();
    }, $message);
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
}

function perksAcceptsAtCommit(Closure $write): void
{
    schemaAccepts(function () use ($write): void {
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        $write();
        perksCommitChecks();
    });
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
}

/** A checkout of a fresh payer at the bank (WP-14a: a use lives with the attempt), with a coupon discount of $discount taka on $subtotal taka. */
function perksOpenCheckout(int $discount = 50, int $subtotal = 500, array $attributes = []): Checkout
{
    return Checkout::factory()->create([
        'subtotal_taka' => $subtotal,
        'coupon_discount_taka' => $discount,
        'total_taka' => $subtotal - $discount,
        'status' => 'awaiting_payment',
        ...$attributes,
    ]);
}

/** Reverses a use the way the cancel path does: the checkout is cancelled first (verifier round 2 LOW B). */
function perksReverse(CouponRedemption $redemption, string $checkoutStatus = 'cancelled'): void
{
    Checkout::query()->whereKey($redemption->checkout_id)->update(['status' => $checkoutStatus]);
    $redemption->refresh()->update(['reversed_at' => CarbonImmutable::now(), 'reversed_as' => 'let_go']);
}

function perksRedeem(Coupon $coupon, Checkout $checkout, int $discount, array $attributes = []): CouponRedemption
{
    return CouponRedemption::factory()->create([
        'coupon_id' => $coupon->id,
        'checkout_id' => $checkout->id,
        'user_id' => $checkout->payer_user_id,
        'discount_taka' => $discount,
        ...$attributes,
    ]);
}

describe('perk_tiers and customer_types', function (): void {
    it('refuses perk tier values outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => PerkTier::factory()->create($values), $constraint);
    })->with([
        'discount over 100%' => [['discount_bp' => 10001], 'perk_tiers_discount_bp_check'],
        'negative discount' => [['discount_bp' => -1], 'perk_tiers_discount_bp_check'],
        'negative maximum' => [['max_discount_taka' => -1], 'perk_tiers_max_discount_taka_check'],
        'applies to nothing' => [['applies_to' => []], 'perk_tiers_applies_to_check'],
        'applies to a non-purpose' => [['applies_to' => ['booking', 'gift']], 'perk_tiers_applies_to_check'],
    ]);

    it('refuses a NULL purpose in applies_to and a second tier with the same key', function (): void {
        $tier = PerkTier::factory()->create(['is_active' => false]);

        schemaRefuses(fn () => DB::statement("UPDATE perk_tiers SET applies_to = ARRAY['booking', NULL] WHERE id = ?", [$tier->id]), 'perk_tiers_applies_to_check');
        schemaRefuses(fn () => PerkTier::factory()->create(['key' => $tier->key]), 'perk_tiers_key_unique');
        schemaAccepts(fn () => PerkTier::factory()->create(['discount_bp' => 0, 'max_discount_taka' => null,
            'applies_to' => ['booking', 'doctor_chat', 'package', 'plan', 'service_order', 'wallet_topup', 'fee_difference']]));
    });

    it('refuses a customer type outside the rules and a second default', function (): void {
        schemaRefuses(fn () => CustomerType::factory()->create(['token_earn_bp' => 10001]), 'customer_types_token_earn_bp_check');
        schemaRefuses(fn () => CustomerType::factory()->create(['token_earn_bp' => -1]), 'customer_types_token_earn_bp_check');
        CustomerType::factory()->create(['is_default' => true]);

        schemaRefuses(fn () => CustomerType::factory()->create(['is_default' => true]), 'customer_types_one_default_unique');
        schemaAccepts(fn () => CustomerType::factory()->count(2)->create(['is_default' => false]));
    });
});

describe('bionic_customers', function (): void {
    it('refuses a short phone hash, an unknown tier or type key and a second row for one shop customer', function (): void {
        $customer = BionicCustomer::factory()->create();

        schemaRefuses(fn () => BionicCustomer::factory()->create(['phone_hash' => random_bytes(31)]), 'bionic_customers_phone_hash_check');
        schemaRefuses(fn () => BionicCustomer::factory()->create(['perk_tier_key' => 'no_such_tier']), 'bionic_customers_perk_tier_key_foreign');
        schemaRefuses(fn () => BionicCustomer::factory()->create(['customer_type_key' => 'no_such_type']), 'bionic_customers_customer_type_key_foreign');
        schemaRefuses(fn () => BionicCustomer::factory()->create(['shop_customer_ref' => $customer->shop_customer_ref]), 'bionic_customers_shop_customer_ref_unique');
        schemaRefuses(fn () => PerkTier::query()->where('key', $customer->perk_tier_key)->delete(), 'bionic_customers_perk_tier_key_foreign');
    });
});

describe('bionic_links', function (): void {
    it('links a login with its own given bionic_link consent', function (): void {
        schemaAccepts(fn () => BionicLink::factory()->create());
    });

    it('refuses a consent that is not the linking login\'s own given bionic_link consent (decision 5)', function (string $case): void {
        $user = User::factory()->create();
        $own = Person::factory()->create(['user_id' => $user->id]);
        $consent = match ($case) {
            'another person' => ConsentRecord::factory()->create(['context' => 'bionic_link']),
            'another context' => ConsentRecord::factory()->create(['person_id' => $own->id, 'context' => 'signup']),
            'withdrawn' => ConsentRecord::factory()->create(['person_id' => $own->id, 'context' => 'bionic_link', 'action' => 'withdrawn']),
        };

        schemaRefuses(fn () => BionicLink::factory()->create(['user_id' => $user->id, 'consent_record_id' => $consent->id]),
            'is not a given bionic_link consent of the linking user\'s own person');
    })->with(['another person', 'another context', 'withdrawn']);

    it('keeps one live link per login and per shop customer; an unlinked one makes room', function (): void {
        $link = BionicLink::factory()->create();

        schemaRefuses(fn () => BionicLink::factory()->create(['user_id' => $link->user_id]), 'bionic_links_one_live_per_user_unique');
        schemaRefuses(fn () => BionicLink::factory()->create(['bionic_customer_id' => $link->bionic_customer_id]), 'bionic_links_one_live_per_customer_unique');

        $link->update(['unlinked_at' => CarbonImmutable::now()]);
        schemaAccepts(fn () => BionicLink::factory()->create(['user_id' => $link->user_id, 'bionic_customer_id' => $link->bionic_customer_id]));
    });

    it('freezes who, which customer, which consent and when; unlinked_at is set once and after the link', function (array $change, string $message): void {
        $link = BionicLink::factory()->create(['linked_at' => CarbonImmutable::parse('2026-12-01 10:00:00+00')]);
        if (array_key_exists('second_unlink', $change)) {
            $link->update(['unlinked_at' => CarbonImmutable::parse('2026-12-02 10:00:00+00')]);
            $change = ['unlinked_at' => $change['second_unlink']];
        }
        if (($change['consent_record_id'] ?? null) === 'other') {
            $change['consent_record_id'] = BionicLinkFactory::linkConsentFor((string) $link->user_id);
        }

        schemaRefuses(fn () => $link->refresh()->update($change), $message);
    })->with([
        'user' => [['user_id' => null], 'never change'],
        'consent' => [['consent_record_id' => 'other'], 'never change'],
        'link time' => [['linked_at' => '2026-12-01 11:00:00+00'], 'never change'],
        'unlinked before linked' => [['unlinked_at' => '2026-11-30 10:00:00+00'], 'bionic_links_unlinked_at_check'],
        'unlink cleared' => [['second_unlink' => null], 'unlinked_at is set once'],
        'unlink moved' => [['second_unlink' => '2026-12-03 10:00:00+00'], 'unlinked_at is set once'],
    ]);
});

describe('coupons', function (): void {
    it('refuses coupon values outside the rules (one rule broken per value)', function (array $values, string $constraint): void {
        // Off: what it costs is asked only when it goes on (Wp14SchemaTest).
        schemaRefuses(fn () => Coupon::factory()->create(['is_active' => false, ...$values]), $constraint);
    })->with([
        'kind' => [['kind' => 'free'], 'coupons_kind_check'],
        'percent with no value (spec NULL hole)' => [['kind' => 'percent', 'value_bp' => null, 'value_taka' => null], 'coupons_value_check'],
        'percent with a taka value too' => [['kind' => 'percent', 'value_bp' => 1000, 'value_taka' => 50], 'coupons_value_check'],
        'percent over 100%' => [['kind' => 'percent', 'value_bp' => 10001, 'value_taka' => null], 'coupons_value_check'],
        'percent of zero' => [['kind' => 'percent', 'value_bp' => 0, 'value_taka' => null], 'coupons_value_check'],
        'fixed with no value' => [['value_taka' => null], 'coupons_value_check'],
        'fixed of zero' => [['value_taka' => 0], 'coupons_value_check'],
        'fixed with a percent too' => [['value_bp' => 1000], 'coupons_value_check'],
        'negative maximum discount' => [['max_discount_taka' => -1], 'coupons_max_discount_taka_check'],
        'negative minimum spend' => [['min_spend_taka' => -1], 'coupons_min_spend_taka_check'],
        'applies to nothing' => [['applies_to' => []], 'coupons_applies_to_check'],
        'applies to a non-purpose' => [['applies_to' => ['gift']], 'coupons_applies_to_check'],
        'ends when it starts' => [['valid_from' => '2026-12-01 00:00:00+00', 'valid_to' => '2026-12-01 00:00:00+00'], 'coupons_valid_range_check'],
        'no uses' => [['max_uses' => 0], 'coupons_max_uses_check'],
        'no uses per user' => [['max_uses_per_user' => 0], 'coupons_max_uses_per_user_check'],
        'blank code' => [['code' => '   '], 'coupons_code_check'],
    ]);

    it('keeps a code unique whatever its letter case (citext) and accepts the edges', function (): void {
        Coupon::factory()->create(['code' => 'SAVE10']);

        schemaRefuses(fn () => Coupon::factory()->create(['code' => 'save10']), 'coupons_code_unique');
        schemaAccepts(fn () => Coupon::factory()->percent(10000)->create(['max_discount_taka' => 0, 'max_uses' => 1]));
        schemaAccepts(fn () => Coupon::factory()->percent(1)->create());
    });
});

describe('coupon_redemptions', function (): void {
    it('accepts a use within every limit, and the discounts add up at commit', function (): void {
        perksAcceptsAtCommit(fn () => CouponRedemption::factory()->create());
    });

    it('refuses a use that breaks a coupon limit or term (decision 7, R19)', function (string $case, string $message): void {
        $coupon = Coupon::factory()->create(match ($case) {
            'inactive coupon' => ['is_active' => false],
            'not valid yet' => ['valid_from' => CarbonImmutable::now()->addDay()],
            'expired' => ['valid_from' => CarbonImmutable::now()->subDays(10), 'valid_to' => CarbonImmutable::now()->subDay()],
            default => [],
        });
        $attributes = match ($case) {
            'born reversed' => ['reversed_at' => CarbonImmutable::now()],
            'time in the future' => ['redeemed_at' => CarbonImmutable::now()->addHour()],
            default => [],
        };

        schemaRefuses(fn () => perksRedeem($coupon, perksOpenCheckout(), 50, $attributes), $message);
    })->with([
        'born reversed' => ['born reversed', 'is created live'],
        'time in the future' => ['time in the future', 'is in the future'],
        'inactive coupon' => ['inactive coupon', 'is not active'],
        'not valid yet' => ['not valid yet', 'is not valid now'],
        'expired' => ['expired', 'is not valid now'],
    ]);

    it('refuses a use past max_uses; a reversed use frees its place (decision 7)', function (): void {
        $coupon = Coupon::factory()->create(['max_uses' => 2, 'max_uses_per_user' => 5]);
        $first = perksRedeem($coupon, perksOpenCheckout(), 50);
        perksRedeem($coupon, perksOpenCheckout(), 50);

        schemaRefuses(fn () => perksRedeem($coupon, perksOpenCheckout(), 50), 'is used up: 2 live use(s) of at most 2');

        perksReverse($first);
        schemaAccepts(fn () => perksRedeem($coupon, perksOpenCheckout(), 50));
    });

    it('refuses a use past max_uses_per_user for the same payer on another checkout', function (): void {
        $coupon = Coupon::factory()->create(['max_uses_per_user' => 1]);
        $first = perksOpenCheckout();
        perksRedeem($coupon, $first, 50);
        $second = perksOpenCheckout(attributes: ['person_id' => $first->person_id, 'payer_user_id' => $first->payer_user_id]);

        schemaRefuses(fn () => perksRedeem($coupon, $second, 50), 'already has 1 live use(s) of at most 1 per user');
        schemaAccepts(fn () => perksRedeem($coupon, perksOpenCheckout(), 50));
    });

    it('refuses a second use of one coupon on one checkout, a user who is not the payer, and a settled checkout', function (): void {
        $coupon = Coupon::factory()->create(['max_uses_per_user' => 5]);
        $checkout = perksOpenCheckout();
        perksRedeem($coupon, $checkout, 50);

        schemaRefuses(fn () => perksRedeem($coupon, $checkout, 50), 'coupon_redemptions_one_live_per_checkout_unique');
        schemaRefuses(fn () => perksRedeem(Coupon::factory()->create(), perksOpenCheckout(), 50, ['user_id' => User::factory()->create()->id]),
            'coupon_redemptions_checkout_payer_foreign');
        $paid = Checkout::factory()->paid()->create();
        schemaRefuses(fn () => perksRedeem(Coupon::factory()->create(), $paid, 50), 'is paid, a coupon is redeemed only on an open checkout');
        schemaRefuses(fn () => perksRedeem(Coupon::factory()->create(), perksOpenCheckout(0), 0), 'coupon_redemptions_discount_taka_check');
    });

    it('refuses a discount the coupon does not give (R4)', function (array $coupon, int $subtotal, string $purpose, int $discount, string $message): void {
        $model = Coupon::factory()->create($coupon);
        $checkout = perksOpenCheckout($discount, $subtotal, ['purpose_type' => $purpose]);

        schemaRefuses(fn () => perksRedeem($model, $checkout, $discount), $message);
    })->with([
        'fixed above its value' => [['value_taka' => 50], 500, 'booking', 51, 'is above the coupon value 50 taka'],
        // 10% of 455 = 45.5, rounded half up = 46.
        'percent above its value' => [['kind' => 'percent', 'value_bp' => 1000, 'value_taka' => null, 'max_discount_taka' => 100], 455, 'booking', 47, 'is above the coupon value 46 taka'],
        'above the maximum discount' => [['kind' => 'percent', 'value_bp' => 5000, 'value_taka' => null, 'max_discount_taka' => 100], 500, 'booking', 101, 'is above its maximum discount 100 taka'],
        'below the minimum spend' => [['min_spend_taka' => 501], 500, 'booking', 50, 'is below the minimum spend 501 taka'],
        'purpose it does not apply to' => [['applies_to' => ['package']], 500, 'booking', 50, 'does not apply to a booking checkout'],
    ]);

    it('accepts a discount at exactly the coupon caps (R4 edges, half up)', function (): void {
        $coupon = Coupon::factory()->percent(1000)->create(['max_discount_taka' => 46, 'min_spend_taka' => 455, 'applies_to' => ['booking', 'package']]);

        perksAcceptsAtCommit(fn () => perksRedeem($coupon, perksOpenCheckout(46, 455), 46));
    });

    it('keeps the coupon discount of a checkout at the bank equal to its use, and none on a cancelled one, at commit', function (): void {
        $coupon = Coupon::factory()->create(['max_uses_per_user' => 5]);

        $checkout = perksOpenCheckout(50);
        $redemption = perksRedeem($coupon, $checkout, 50);
        perksReverse($redemption);
        perksAcceptsAtCommit(fn () => null);

        perksRefusesAtCommit(fn () => perksOpenCheckout(50), 'is awaiting_payment with a coupon discount of 50 taka, but its coupon uses sum to 0');
        perksRefusesAtCommit(fn () => perksRedeem($coupon, perksOpenCheckout(50), 40), 'but its coupon uses sum to 40');
        $other = perksOpenCheckout(50);
        perksRedeem($coupon, $other, 50);
        perksRefusesAtCommit(fn () => $other->refresh()->update(['coupon_discount_taka' => 0, 'total_taka' => 500]), 'uses sum to 50');
    });

    it('re-checks the caps when the checkout changes after the use (R4, every write path)', function (string $change): void {
        $coupon = Coupon::factory()->percent(1000)->create(['applies_to' => ['booking']]);
        $checkout = perksOpenCheckout(50, 500);
        perksRedeem($coupon, $checkout, 50);
        perksCommitChecks();

        $update = $change === 'subtotal lowered'
            ? ['subtotal_taka' => 400, 'total_taka' => 350]
            : ['purpose_type' => 'package'];
        schemaRefuses(function () use ($checkout, $update): void {
            $checkout->refresh()->update($update);
        }, $change === 'subtotal lowered' ? 'is above the coupon value 40 taka' : 'does not apply to a package checkout');
    })->with(['subtotal lowered', 'purpose changed']);

    it('freezes a use: coupon, user, checkout, discount, time and device never change', function (array $change): void {
        $redemption = CouponRedemption::factory()->create();
        if (($change['checkout_id'] ?? null) === 'other') {
            $change['checkout_id'] = perksOpenCheckout()->id;
        }

        schemaRefuses(fn () => $redemption->refresh()->update($change), 'never change');
    })->with([
        'coupon' => [['coupon_id' => null]],
        'checkout' => [['checkout_id' => 'other']],
        'discount' => [['discount_taka' => 10]],
        'time' => [['redeemed_at' => '2026-01-01 00:00:00+00']],
        'device' => [['device_fingerprint_hash' => str_repeat('a', 32)]],
    ]);

    it('sets reversed_at once and never clears it (R2: a re-use is a new row)', function (): void {
        $redemption = CouponRedemption::factory()->create();
        perksReverse($redemption);

        schemaRefuses(fn () => $redemption->refresh()->update(['reversed_at' => null]), 'reversed_at is set once');
        schemaRefuses(fn () => $redemption->refresh()->update(['reversed_at' => CarbonImmutable::now()->addMinute()]), 'reversed_at is set once');
        $early = CouponRedemption::factory()->create();
        Checkout::query()->whereKey($early->checkout_id)->update(['status' => 'cancelled']);
        schemaRefuses(fn () => DB::statement("UPDATE coupon_redemptions SET reversed_as = 'let_go', reversed_at = redeemed_at - interval '1 second' WHERE id = ?", [$early->id]),
            'coupon_redemptions_reversed_at_check');
    });

    it('lets a use go while its checkout is not settled (verifier round 2 LOW B, WP-14a V3)', function (string $status, ?string $message): void {
        $redemption = perksRedeem(Coupon::factory()->create(), perksOpenCheckout(), 50);
        // money_paid_taka as a paid checkout holds it (checkouts_paid_amount_check); 0 for the other statuses.
        Checkout::query()->whereKey($redemption->checkout_id)->update(['status' => $status, 'money_paid_taka' => $status === 'paid' ? 450 : 0]);
        $reverse = fn () => $redemption->refresh()->update(['reversed_at' => CarbonImmutable::now(), 'reversed_as' => 'let_go']);

        $message === null ? schemaAccepts($reverse) : schemaRefuses($reverse, $message);
    })->with([
        'open' => ['open', null],
        'awaiting payment' => ['awaiting_payment', null],
        'paid' => ['paid', 'its basket is paid, it comes back only when everything is given back'],
        'cancelled' => ['cancelled', null],
        'expired' => ['expired', null],
    ]);

    it('keeps the place of a use on a paid checkout: a reversal there cannot free a second discounted checkout (LOW B repro)', function (): void {
        $coupon = Coupon::factory()->create(['max_uses' => 1, 'max_uses_per_user' => 5]);
        $first = perksRedeem($coupon, perksOpenCheckout(), 50);
        Checkout::query()->whereKey($first->checkout_id)->update(['status' => 'paid', 'money_paid_taka' => 450]);

        schemaRefuses(fn () => $first->refresh()->update(['reversed_at' => CarbonImmutable::now(), 'reversed_as' => 'let_go']), 'its basket is paid');
        schemaRefuses(fn () => perksRedeem($coupon, perksOpenCheckout(), 50), 'is used up: 1 live use(s) of at most 1');
    });

    it('refuses a checkout with a reversed use becoming paid or free (it gave its coupon back)', function (string $status): void {
        // A 50 taka basket the coupon covers in full, so it may become paid (with 0 paid) or free.
        $redemption = perksRedeem(Coupon::factory()->create(), perksOpenCheckout(50, 50), 50);
        perksReverse($redemption, 'expired');

        perksRefusesAtCommit(fn () => Checkout::query()->whereKey($redemption->checkout_id)->update(['status' => $status]),
            'but its coupon uses sum to 0');
        schemaAccepts(fn () => Checkout::query()->whereKey($redemption->checkout_id)->update(['status' => 'cancelled']));
    })->with(['paid', 'free']);

    it('never deletes a use and keeps a used coupon (R2)', function (): void {
        $redemption = CouponRedemption::factory()->create();

        schemaRefuses(fn () => $redemption->delete(), 'table coupon_redemptions: DELETE refused');
        perksCommitChecks();
        schemaRefuses(fn () => DB::statement('TRUNCATE coupon_redemptions'), 'table coupon_redemptions: TRUNCATE refused');
        schemaRefuses(fn () => Coupon::query()->whereKey($redemption->coupon_id)->delete(), 'coupon_redemptions_coupon_id_foreign');
    });
});

describe('invite_codes and invite_redemptions', function (): void {
    it('refuses an invite code that does not read well on a phone (decision 9)', function (string $code): void {
        schemaRefuses(fn () => InviteCode::factory()->create(['code' => $code]), 'invite_codes_code_check');
    })->with(['abc123', 'ABC12', 'ABCDEFGHIJKLMNOPQ', 'ABC-123', 'ABC 123']);

    it('gives one code per login, unique, whose owner never changes', function (): void {
        $code = InviteCode::factory()->create(['code' => 'ABC123']);

        schemaAccepts(fn () => InviteCode::factory()->create(['code' => 'ABCDEFGHIJ123456']));
        schemaRefuses(fn () => InviteCode::factory()->create(['user_id' => $code->user_id]), 'invite_codes_user_id_unique');
        schemaRefuses(fn () => InviteCode::factory()->create(['code' => 'ABC123']), 'invite_codes_code_unique');
        schemaRefuses(fn () => $code->update(['user_id' => User::factory()->create()->id]), 'its owner never changes');
        schemaAccepts(fn () => $code->refresh()->update(['code' => 'XYZ789']));
    });

    it('refuses the code owner as their own invitee and a second inviter for one login (decision 9)', function (): void {
        $code = InviteCode::factory()->create();
        $redemption = InviteRedemption::factory()->create(['invite_code_id' => $code->id]);

        schemaRefuses(fn () => InviteRedemption::factory()->create(['invite_code_id' => $code->id, 'invitee_user_id' => $code->user_id]),
            'cannot use their own invite code');
        schemaRefuses(fn () => InviteRedemption::factory()->create(['invitee_user_id' => $redemption->invitee_user_id]), 'invite_redemptions_invitee_user_id_unique');
    });

    it('freezes the code and the invitee, sets qualified_at once, and never deletes (R2)', function (): void {
        $this->seed(SettingDefinitionSeeder::class);
        $redemption = InviteRedemption::factory()->create();

        schemaRefuses(fn () => $redemption->refresh()->update(['invitee_user_id' => User::factory()->create()->id]), 'code and invitee never change');
        schemaRefuses(fn () => $redemption->refresh()->update(['invite_code_id' => InviteCode::factory()->create()->id]), 'code and invitee never change');
        Perks::inviteCounts($redemption);
        schemaRefuses(fn () => $redemption->refresh()->update(['qualified_at' => null]), 'qualified_at is set once');
        schemaRefuses(fn () => $redemption->refresh()->update(['qualified_at' => CarbonImmutable::now()->addDay()]), 'qualified_at is set once');
        schemaRefuses(fn () => $redemption->delete(), 'table invite_redemptions: DELETE refused');
        perksCommitChecks();
        schemaRefuses(fn () => DB::statement('TRUNCATE invite_redemptions'), 'table invite_redemptions: TRUNCATE refused');
    });

    it('takes as reward only the invite_reward token entry of this redemption, after it qualified, once', function (): void {
        $this->seed(SettingDefinitionSeeder::class);
        $redemption = InviteRedemption::factory()->create();
        $entryFor = fn (EntryKind $kind, string $sourceType, string $sourceId): string => TokenLotFactory::earn(
            (string) User::factory()->create()->id, 10, $kind, $sourceType, $sourceId);

        schemaRefuses(fn () => $redemption->refresh()->update(['reward_entry_id' => $entryFor(EntryKind::InviteReward, 'invite_redemption', $redemption->id)]),
            'invite_redemptions_reward_check');
        Perks::inviteCounts($redemption);
        schemaRefuses(fn () => $redemption->refresh()->update(['reward_entry_id' => $entryFor(EntryKind::TokenEarn, 'invite_redemption', $redemption->id)]),
            'is not the token-book invite_reward entry of this redemption');
        schemaRefuses(fn () => $redemption->refresh()->update(['reward_entry_id' => $entryFor(EntryKind::InviteReward, 'invite_redemption', (string) Str::uuid7())]),
            'is not the token-book invite_reward entry of this redemption');

        $redemption->refresh()->update(['reward_entry_id' => $entryFor(EntryKind::InviteReward, 'invite_redemption', $redemption->id)]);
        schemaRefuses(fn () => $redemption->refresh()->update(['reward_entry_id' => null]), 'reward_entry_id is set once');
    });
});

describe('token_earn_rules', function (): void {
    it('refuses rule values outside the spec rules (one rule broken per value)', function (array $values, string $constraint): void {
        schemaRefuses(fn () => TokenEarnRule::factory()->create($values), $constraint);
    })->with([
        'transaction type' => [['transaction_type' => 'gift'], 'token_earn_rules_transaction_type_check'],
        'booking kind' => [['booking_kind' => 'walk_in'], 'token_earn_rules_booking_kind_check'],
        'mode' => [['mode' => 'chat'], 'token_earn_rules_mode_check'],
        'negative minimum' => [['min_amount_taka' => -1], 'token_earn_rules_min_amount_taka_check'],
        'negative maximum' => [['max_amount_taka' => -1], 'token_earn_rules_max_amount_taka_check'],
        'maximum below minimum' => [['min_amount_taka' => 100, 'max_amount_taka' => 99], 'token_earn_rules_amount_range_check'],
        'negative rate' => [['tokens_per_taka' => -1], 'token_earn_rules_tokens_per_taka_check'],
        'negative fixed' => [['tokens_per_taka' => null, 'fixed_tokens' => -1], 'token_earn_rules_fixed_tokens_check'],
        'both rates' => [['fixed_tokens' => 10], 'token_earn_rules_one_rate_check'],
        'no rate' => [['tokens_per_taka' => null], 'token_earn_rules_one_rate_check'],
        'ends when it starts' => [['valid_from' => '2026-12-01 00:00:00+00', 'valid_to' => '2026-12-01 00:00:00+00'], 'token_earn_rules_valid_range_check'],
    ]);

    it('accepts every booking kind of bookings.kind (decision 15) and the edges', function (string $kind): void {
        schemaAccepts(fn () => TokenEarnRule::factory()->create(['booking_kind' => $kind, 'mode' => 'audio', 'tokens_per_taka' => 0,
            'min_amount_taka' => 0, 'max_amount_taka' => 0]));
    })->with(['scheduled', 'instant', 'follow_up', 'referral', 'report_followup', 'alert_followup']);

    it('keeps the terms of a rule forever; only name, priority, valid_to and is_active change (R13)', function (array $change): void {
        $rule = TokenEarnRule::factory()->create(['valid_from' => '2026-12-01 00:00:00+00']);
        if (($change['doctor_id'] ?? null) === 'doctor') {
            $change['doctor_id'] = Doctor::factory()->create()->id;
        }

        schemaRefuses(fn () => $rule->refresh()->update($change), 'its terms never change');
    })->with([
        'rate' => [['tokens_per_taka' => 2]],
        'to a fixed number' => [['tokens_per_taka' => null, 'fixed_tokens' => 100]],
        'transaction type' => [['transaction_type' => 'consult']],
        'booking kind' => [['booking_kind' => 'instant']],
        'mode' => [['mode' => 'video']],
        'doctor' => [['doctor_id' => 'doctor']],
        'amount band' => [['min_amount_taka' => 10]],
        'start' => [['valid_from' => '2026-11-01 00:00:00+00']],
        'partner service' => [['partner_service_id' => '01a26990-0000-7000-8000-000000000001']],
    ]);

    it('lets the name, priority, end and switch change, and keeps a rule a lot names', function (): void {
        $rule = TokenEarnRule::factory()->create();

        schemaAccepts(fn () => $rule->update(['name' => 'Renamed', 'priority' => 5, 'valid_to' => CarbonImmutable::now()->addMonth(), 'is_active' => false]));
        TokenLot::factory()->create(['earn_rule_id' => $rule->id]);
        schemaRefuses(fn () => $rule->delete(), 'token_lots_earn_rule_id_foreign');
    });
});

describe('token_lots (single-row rules; the book is TokenBookTest)', function (): void {
    it('refuses lot values outside the rules (one rule broken per value)', function (array $values, string $constraint): void {
        if (($values['amount'] ?? null) === 0) {
            // The kit refuses a zero line, so the lot names a real entry of its own transaction.
            $values['earned_entry_id'] = TokenLotFactory::earn((string) User::factory()->create()->id, 10, EntryKind::TokenEarn, 'shop_order', (string) Str::uuid7());
        }

        schemaRefuses(fn () => TokenLot::factory()->create($values), $constraint);
    })->with([
        'source' => [['source' => 'gift'], 'token_lots_source_check'],
        'shop lot with no ref' => [['shop_order_ref' => null], 'token_lots_source_ref_check'],
        'shop lot with a checkout' => [['source_checkout_id' => '01a26990-0000-7000-8000-000000000001'], 'token_lots_source_ref_check'],
        'service lot with no checkout' => [['source' => 'service_purchase', 'shop_order_ref' => null], 'token_lots_source_ref_check'],
        'invite lot with a ref' => [['source' => 'invite'], 'token_lots_source_ref_check'],
        'refund lot with a ref' => [['source' => 'refund_reissue'], 'token_lots_source_ref_check'],
        'zero amount' => [['amount' => 0], 'token_lots_amount_check'],
    ]);

    it('refuses an earn rule on an invite or refund lot', function (): void {
        $rule = TokenEarnRule::factory()->create();
        $user = (string) User::factory()->create()->id;
        $entry = TokenLotFactory::earn($user, 10, EntryKind::InviteReward, 'invite_redemption', (string) Str::uuid7());

        schemaRefuses(fn () => TokenLot::factory()->create(['user_id' => $user, 'source' => 'invite', 'shop_order_ref' => null,
            'amount' => 10, 'earned_entry_id' => $entry, 'earn_rule_id' => $rule->id]), 'token_lots_earn_rule_check');
    });

    it('creates a lot full and unexpired', function (array $values, string $message): void {
        schemaRefuses(fn () => TokenLot::factory()->create($values), $message);
    })->with([
        'not full' => [['remaining' => 999], 'is born full'],
        'expired at birth' => [['expired_tokens' => 1000, 'expired_at' => '2026-12-01 00:00:00+00'], 'is born unexpired'],
    ]);

    it('keeps one lot per cause and per entry (decision 6)', function (): void {
        $lot = TokenLot::factory()->create();
        $user = (string) User::factory()->create()->id;

        // A fresh entry (another source id), so the kit's one-entry-per-source index does not answer first.
        schemaRefuses(fn () => TokenLot::factory()->create(['user_id' => $user, 'shop_order_ref' => $lot->shop_order_ref,
            'earned_entry_id' => TokenLotFactory::earn($user, 1000, EntryKind::TokenEarn, 'shop_order', (string) Str::uuid7())]), 'token_lots_shop_order_ref_unique');
        schemaRefuses(fn () => TokenLot::factory()->create(['earned_entry_id' => $lot->earned_entry_id]), 'token_lots_earned_entry_id_unique');
        schemaRefuses(fn () => DB::statement("INSERT INTO token_lots (user_id, earned_entry_id, source, amount, remaining, expires_at)
            VALUES (?, ?, 'invite', 5, 5, now() + interval '1 year')", [$lot->user_id, $lot->earned_entry_id]), 'token_lots_entry_user_unique');
    });

    it('freezes everything but remaining, which only goes down (decision 6)', function (array $change, string $message): void {
        $lot = TokenLot::factory()->create();

        schemaRefuses(fn () => $lot->refresh()->update($change), $message);
    })->with([
        'user' => [['user_id' => '01a26990-0000-7000-8000-000000000001'], 'only remaining changes'],
        'amount' => [['amount' => 2000], 'only remaining changes'],
        'expiry' => [['expires_at' => '2099-01-01 00:00:00+00'], 'only remaining changes'],
        'source' => [['shop_order_ref' => 'OTHER'], 'only remaining changes'],
        'remaining up' => [['remaining' => 1001], 'remaining only goes down'],
        'remaining below zero' => [['remaining' => -1], 'shrinks only by what was put aside'],
        'expired_at alone' => [['expired_at' => '2026-12-01 00:00:00+00'], 'expired_at is stamped with expired_tokens'],
    ]);

    it('expires a lot only after expires_at, taking exactly what is left, once (R1)', function (): void {
        $future = TokenLot::factory()->create();
        $past = TokenLot::factory()->create(['expires_at' => CarbonImmutable::now()->subMinute()]);

        schemaRefuses(fn () => $future->refresh()->update(['remaining' => 0, 'expired_tokens' => 1000]), 'cannot expire before then');
        schemaRefuses(fn () => $past->refresh()->update(['remaining' => 0, 'expired_tokens' => 999]), 'expiry takes exactly what is left (1000 tokens)');
        schemaRefuses(fn () => $past->refresh()->update(['remaining' => 100, 'expired_tokens' => 900]), 'expiry takes exactly what is left');

        $past->update(['remaining' => 0, 'expired_tokens' => 1000, 'expired_at' => '2000-01-01 00:00:00+00']);
        expect(DB::scalar('SELECT expired_at = now() FROM token_lots WHERE id = ?', [$past->id]))->toBeTrue();
        schemaRefuses(fn () => $past->refresh()->update(['expired_tokens' => 300]), 'expired: it is final');
    });

    it('refuses spending a lot once its expiry time has come: only the expiry takes what is left (verifier round 1 LOW 3)', function (): void {
        $past = TokenLot::factory()->create(['expires_at' => CarbonImmutable::now()->subMinute()]);
        // expires_at at the transaction time itself counts as come (expires_at <= now()).
        $exact = TokenLot::factory()->create(['expires_at' => (string) DB::scalar('SELECT now()')]);
        $future = TokenLot::factory()->create();

        schemaRefuses(fn () => $past->refresh()->update(['remaining' => 400]), 'shrinks only by what was put aside');
        schemaRefuses(fn () => $past->refresh()->update(['remaining' => 0]), 'shrinks only by what was put aside');
        schemaRefuses(fn () => $exact->refresh()->update(['remaining' => 999]), 'shrinks only by what was put aside');
        schemaRefuses(fn () => $future->refresh()->update(['remaining' => 400]), 'shrinks only by what was put aside');
        schemaAccepts(fn () => $past->refresh()->update(['remaining' => 0, 'expired_tokens' => 1000]));
        expect($past->refresh()->expired_tokens)->toBe(1000);
    });

    it('never deletes a lot (R2)', function (): void {
        $lot = TokenLot::factory()->create();

        schemaRefuses(fn () => $lot->delete(), 'table token_lots: DELETE refused');
        perksCommitChecks();
        schemaRefuses(fn () => DB::statement('TRUNCATE token_lots'), 'cannot truncate a table referenced in a foreign key constraint');
    });
});

describe('loyalty_tiers and loyalty_status', function (): void {
    it('refuses tier values outside the rules (one rule broken per value)', function (array $values, string $constraint): void {
        schemaRefuses(fn () => LoyaltyTier::factory()->create($values), $constraint);
    })->with([
        'measure' => [['measure' => 'visits'], 'loyalty_tiers_measure_check'],
        'zero threshold' => [['threshold' => 0], 'loyalty_tiers_threshold_check'],
        'discount over 100%' => [['discount_bp' => 10001], 'loyalty_tiers_discount_bp_check'],
        'negative maximum' => [['max_discount_taka' => -1], 'loyalty_tiers_max_discount_taka_check'],
        'applies to nothing' => [['applies_to' => []], 'loyalty_tiers_applies_to_check'],
        'applies to a fee difference' => [['applies_to' => ['booking', 'fee_difference']], 'loyalty_tiers_applies_to_check'],
        'applies to a wallet top-up' => [['applies_to' => ['wallet_topup']], 'loyalty_tiers_applies_to_check'],
        'ends when it starts' => [['valid_from' => '2026-12-01 00:00:00+00', 'valid_to' => '2026-12-01 00:00:00+00'], 'loyalty_tiers_valid_range_check'],
    ]);

    it('keeps one active tier per measure and threshold; a retired one may share them', function (): void {
        $tier = LoyaltyTier::factory()->create();

        schemaRefuses(fn () => LoyaltyTier::factory()->create(['measure' => $tier->measure, 'threshold' => $tier->threshold]),
            'loyalty_tiers_active_measure_threshold_unique');
        schemaAccepts(fn () => LoyaltyTier::factory()->create(['measure' => $tier->measure, 'threshold' => $tier->threshold, 'is_active' => false]));
        schemaAccepts(fn () => LoyaltyTier::factory()->create(['applies_to' => ['booking', 'doctor_chat', 'package', 'plan', 'service_order']]));
    });

    it('keeps the terms of a tier forever; only names, sort, end and switch change (R13)', function (array $change): void {
        $tier = LoyaltyTier::factory()->create(['valid_from' => '2026-12-01 00:00:00+00']);

        schemaRefuses(fn () => $tier->refresh()->update($change), 'its terms never change');
    })->with([
        'key' => [['key' => 'renamed_key']],
        'measure' => [['measure' => 'paid_consults']],
        'threshold' => [['threshold' => 1]],
        'discount' => [['discount_bp' => 900]],
        'maximum' => [['max_discount_taka' => 500]],
        'applies to' => [['applies_to' => ['booking', 'plan']]],
        'start' => [['valid_from' => '2026-11-01 00:00:00+00']],
    ]);

    it('lets the names, sort, end and switch of a tier change', function (): void {
        $tier = LoyaltyTier::factory()->create();

        schemaAccepts(fn () => $tier->update(['name_en' => 'Gold', 'name_bn' => 'সোনা', 'sort' => 3,
            'valid_to' => CarbonImmutable::now()->addYear(), 'is_active' => false]));
    });

    it('keeps one status per login with counters >= 0; computed_at only moves forward; never deleted (decision 8, R2)', function (): void {
        $status = LoyaltyStatus::factory()->create(['computed_at' => '2026-12-10 00:00:00+00']);

        schemaRefuses(fn () => LoyaltyStatus::factory()->create(['user_id' => $status->user_id]), 'loyalty_status_user_id_unique');
        schemaRefuses(fn () => LoyaltyStatus::factory()->create(['spend_taka_window' => -1]), 'loyalty_status_spend_taka_window_check');
        schemaRefuses(fn () => LoyaltyStatus::factory()->create(['paid_consults_window' => -1]), 'loyalty_status_paid_consults_window_check');
        schemaRefuses(fn () => $status->refresh()->update(['computed_at' => '2026-12-09 23:59:59+00']), 'computed_at only moves forward');
        schemaRefuses(fn () => $status->refresh()->update(['user_id' => User::factory()->create()->id]), 'the user never changes');

        $tier = LoyaltyTier::factory()->create();
        schemaAccepts(fn () => $status->refresh()->update(['computed_at' => '2026-12-11 00:00:00+00', 'spend_taka_window' => 5000, 'tier_id' => $tier->id]));
        schemaAccepts(fn () => $status->refresh()->update(['computed_at' => '2026-12-11 00:00:00+00']));
        schemaRefuses(fn () => $tier->delete(), 'loyalty_status_tier_id_foreign');
        schemaRefuses(fn () => $status->delete(), 'table loyalty_status: DELETE refused');
        perksCommitChecks();
        schemaRefuses(fn () => DB::statement('TRUNCATE loyalty_status'), 'table loyalty_status: TRUNCATE refused');
    });
});
