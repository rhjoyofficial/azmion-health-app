<?php

declare(strict_types=1);

namespace App\Modules\Perks\Support;

use App\Core\Money\Money;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Payments\Contracts\DiscountedBasket;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Perks\Models\Coupon;
use App\Modules\Perks\Models\CouponRedemption;
use Illuminate\Support\Facades\DB;

/** Reads codes, and is the only writer of `coupon_redemptions`. The caller holds the basket and then the coupon (rows 9 and 9b). */
final readonly class CouponDesk
{
    /** A longer text is no code of ours. */
    private const int LONGEST = 40;

    public function __construct(private SettingsService $settings, private CodeTries $tries, private OwnDoctor $own, private Clock $clock) {}

    /** Case and spaces do not count: people type a code from a paper. */
    public static function clean(?string $code): ?string
    {
        $code ??= '';
        // A text that is not UTF-8 stays as it is: it is a wrong code, not no code.
        $clean = strtoupper(preg_replace('/\s+/u', '', $code) ?? $code);

        return $clean === '' ? null : $clean;
    }

    public function find(string $code): ?Coupon
    {
        // No coupon can be named by a text that is not UTF-8, and the database would refuse the question.
        return mb_strlen($code) > self::LONGEST || ! mb_check_encoding($code, 'UTF-8') || str_contains($code, "\0") ? null : Coupon::query()->where('code', $code)->first();
    }

    /**
     * What this code gives for this basket now. The one place where a typed code is read. Wrong, ended and switched off are one answer, and only
     * that one counts as a try; the other answers go to somebody who has a real code in hand.
     *
     * @throws PaymentProblem coupons_paused (409), too_many_codes (429), coupon_wrong, coupon_used, coupon_used_up, coupon_min_spend, coupon_not_for_this (422)
     */
    public function read(string $code, DiscountedBasket $basket): Coupon
    {
        if (! $this->settings->bool('coupons.enabled')) {
            throw new PaymentProblem('coupons_paused', field: 'coupon');
        }
        $coupon = $this->tries->look($basket->payerId, function () use ($code): ?Coupon {
            $coupon = $this->find($code);

            return $coupon !== null && $this->isOn($coupon) ? $coupon : null;
        }) ?? throw new PaymentProblem('coupon_wrong', 422, 'coupon');
        $why = $this->whyNot($coupon, $basket);
        if ($why !== null) {
            throw new PaymentProblem($why, 422, 'coupon', $why === 'coupon_min_spend' ? ['min_taka' => $coupon->min_spend_taka] : []);
        }

        return $coupon;
    }

    /** A percent runs on the list price, half up. */
    public static function worth(Coupon $coupon, int $listTaka): int
    {
        $taka = $coupon->value_taka ?? Money::of($listTaka)->timesBasisPoints((int) $coupon->value_bp)->taka;

        return min($taka, $coupon->max_discount_taka ?? $taka);
    }

    /** The database writes the moments itself: it asks its own clock whether the coupon is on. */
    public function putAside(string $couponId, string $basketId, string $payerId, int $taka): void
    {
        CouponRedemption::query()->create(['coupon_id' => $couponId, 'user_id' => $payerId, 'checkout_id' => $basketId, 'discount_taka' => $taka]);
    }

    /** @param 'let_go'|'returned' $as */
    public function free(string $basketId, string $as): void
    {
        $this->live($basketId)?->forceFill(['reversed_as' => $as])->save();
    }

    public function live(string $basketId): ?CouponRedemption
    {
        return CouponRedemption::query()->where('checkout_id', $basketId)->whereNull('reversed_at')->first();
    }

    /** The coupon of a basket that was let go, when it may still be taken by the rules of today; null: it may not. */
    public function again(DiscountedBasket $basket): ?Coupon
    {
        $use = CouponRedemption::query()->where('checkout_id', $basket->id)->orderByDesc('id')->first();
        $coupon = $use === null || ! $this->settings->bool('coupons.enabled') ? null : Coupon::query()->find($use->coupon_id);

        return $coupon !== null && $this->isOn($coupon) && $this->whyNot($coupon, $basket) === null ? $coupon : null;
    }

    private function isOn(Coupon $coupon): bool
    {
        $now = $this->clock->now();

        return $coupon->is_active && $coupon->valid_from <= $now && $coupon->valid_to > $now;
    }

    private function whyNot(Coupon $coupon, DiscountedBasket $basket): ?string
    {
        // What this basket has put aside itself is no other use.
        $uses = DB::table('coupon_redemptions')->where('coupon_id', $coupon->id)->whereNull('reversed_at')
            ->when($basket->id !== null, static fn ($query) => $query->where('checkout_id', '<>', $basket->id))
            ->selectRaw('count(*) AS all_uses, count(*) FILTER (WHERE user_id = ?) AS own_uses', [$basket->payerId])->first();

        return match (true) {
            ! in_array($basket->purposeType, $coupon->applies_to, true), $this->own->is($basket) => 'coupon_not_for_this',
            $uses->own_uses >= $coupon->max_uses_per_user => 'coupon_used',
            $coupon->max_uses !== null && $uses->all_uses >= $coupon->max_uses => 'coupon_used_up',
            $basket->listTaka < $coupon->min_spend_taka => 'coupon_min_spend',
            default => null,
        };
    }
}
