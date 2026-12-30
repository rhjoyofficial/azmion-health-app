<?php

declare(strict_types=1);

namespace App\Modules\Perks\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Modules\Payments\Contracts\Discount;
use App\Modules\Payments\Contracts\DiscountedBasket;
use App\Modules\Payments\Contracts\DiscountParts;
use App\Modules\Payments\Contracts\Discounts;
use App\Modules\Payments\Contracts\DiscountWish;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Perks\Models\Coupon;
use App\Modules\Perks\Models\CouponRedemption;
use App\Modules\Perks\Models\PerkReturn;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Steps, a coupon and tokens for one basket: the only way into a price and out of it (plan-WP-14 decisions 1 to 5). */
final readonly class PerkDiscounts implements Discounts
{
    private const int FULL_BP = 10000;

    public function __construct(
        private Steps $steps,
        private CouponDesk $coupons,
        private TokenPurse $purse,
        private OwnDoctor $own,
        private SettingsService $settings,
        private AuditLogger $audit,
    ) {}

    public function lock(array $basketIds, ?string $payerId = null, ?DiscountWish $wish = null): void
    {
        $basketIds = array_values($basketIds);
        $code = CouponDesk::clean($wish?->code);
        $coupons = CouponRedemption::query()->whereIn('checkout_id', $basketIds)->pluck('coupon_id')->push($code === null ? null : $this->coupons->find($code)?->id);
        // Written without a change, not only locked: at REPEATABLE READ a locked row does not stop the later one (repo CLAUDE.md).
        foreach ($coupons->filter()->unique()->sort()->all() as $id) {
            DB::update('UPDATE coupons SET updated_at = updated_at WHERE id = ?', [$id]);
        }

        $payers = Checkout::query()->whereKey($basketIds)->where('tokens_spent', '>', 0)->pluck('payer_user_id')->push(($wish->tokenTaka ?? 0) > 0 ? $payerId : null)->filter()->unique()->values()->all();
        $lots = DB::table('token_lots')->whereIn('user_id', $payers)->where('remaining', '>', 0)->orderBy('id')->pluck('id');
        foreach ($lots as $id) {
            DB::update('UPDATE token_lots SET updated_at = updated_at WHERE id = ?', [$id]);
        }
    }

    public function quote(DiscountedBasket $basket, DiscountWish $wish): Discount
    {
        $steps = $this->steps->of($basket->payerId, $basket->purposeType, $basket->listTaka);
        $left = $basket->listTaka - $steps->total();

        $code = CouponDesk::clean($wish->code);
        $coupon = $code === null ? null : $this->coupons->read($code, $basket);
        $couponTaka = $coupon === null ? 0 : min($left, CouponDesk::worth($coupon, $basket->listTaka));
        $left -= $couponTaka;

        $perTaka = $this->settings->int('tokens.per_taka');
        $most = min(self::mostIn($left, $this->settings->int('tokens.max_redeem_bp')), intdiv($this->purse->free($basket->payerId, $basket->id), $perTaka));
        $most = $most === 0 || $this->own->is($basket) ? 0 : $most;

        return new Discount($steps->perkTaka, $steps->perkTierId, $steps->loyaltyTaka, $steps->loyaltyTierId, $couponTaka, $coupon?->id, $coupon === null ? null : (string) $coupon->code,
            max(0, min($most, $wish->tokenTaka)), $perTaka, $most);
    }

    public function wishOf(string $basketId): DiscountWish
    {
        $use = $this->coupons->live($basketId);
        $code = $use === null ? null : (string) Coupon::query()->findOrFail($use->coupon_id)->code;

        return new DiscountWish($code, $this->purse->heldFor($basketId) === 0 ? 0 : Checkout::query()->findOrFail($basketId)->token_discount_taka);
    }

    public function putAside(string $basketId, Discount $discount): void
    {
        if ($discount->couponTaka === 0 && $discount->tokenTaka === 0) {
            return;
        }
        $payerId = Checkout::query()->findOrFail($basketId)->payer_user_id;
        if ($discount->couponTaka > 0) {
            $this->coupons->putAside($discount->couponId ?? throw new LogicException('a coupon has an id'), $basketId, $payerId, $discount->couponTaka);
        }
        if ($discount->tokenTaka > 0) {
            $this->purse->putAside($basketId, $payerId, $discount->tokens());
        }
    }

    public function letGo(string $basketId): void
    {
        $this->coupons->free($basketId, 'let_go');
        $this->purse->letGo($basketId);
    }

    public function areThere(DiscountedBasket $basket): bool
    {
        $row = Checkout::query()->findOrFail($basket->id ?? throw new LogicException('money came for a basket that is not written'));

        return $this->couponIsThere($basket, $row) && $this->tokensAreThere($basket, $row);
    }

    public function spend(string $basketId): void
    {
        $row = Checkout::query()->findOrFail($basketId);
        if ($row->coupon_discount_taka > 0 && $this->coupons->live($basketId) === null) {
            $last = CouponRedemption::query()->where('checkout_id', $basketId)->orderByDesc('id')->firstOrFail();
            $this->coupons->putAside($last->coupon_id, $basketId, $row->payer_user_id, $row->coupon_discount_taka);
        }
        if ($row->tokens_spent > 0) {
            if ($this->purse->heldFor($basketId) === 0) {
                $this->purse->putAside($basketId, $row->payer_user_id, $row->tokens_spent);
            }
            $this->purse->spend($basketId, $row->payer_user_id);
        }
    }

    public function givenBack(array $basketIds): array
    {
        if ($basketIds === []) {
            return [];
        }
        $rows = PerkReturn::query()->whereIn('checkout_id', array_values($basketIds))->groupBy('checkout_id')->selectRaw("checkout_id,
            coalesce(sum(tier_taka) FILTER (WHERE kind = 'pass'), 0) AS off_tier, coalesce(sum(coupon_taka) FILTER (WHERE kind = 'pass'), 0) AS off_coupon, coalesce(sum(token_taka) FILTER (WHERE kind = 'pass'), 0) AS off_token,
            coalesce(sum(tier_taka) FILTER (WHERE kind <> 'pass'), 0) AS tier, coalesce(sum(coupon_taka) FILTER (WHERE kind <> 'pass'), 0) AS coupon, coalesce(sum(token_taka) FILTER (WHERE kind <> 'pass'), 0) AS token")->toBase()->get();

        return $rows->mapWithKeys(static fn (object $row): array => [(string) $row->checkout_id => [
            'shrunk' => new DiscountParts((int) $row->off_tier, (int) $row->off_coupon, (int) $row->off_token),
            'returned' => new DiscountParts((int) $row->tier, (int) $row->coupon, (int) $row->token),
        ]])->all();
    }

    public function giveBack(string $basketId, string $kind, string $causeRef, ?string $refundId, DiscountParts $parts, bool $byPatient): void
    {
        if ($parts->total() === 0) {
            return;
        }
        $basket = Checkout::query()->findOrFail($basketId);
        $return = PerkReturn::query()->create(['checkout_id' => $basketId, 'kind' => $kind, 'cause_ref' => $causeRef, 'refund_id' => $refundId,
            'tier_taka' => $parts->tierTaka, 'coupon_taka' => $parts->couponTaka, 'token_taka' => $parts->tokenTaka, 'tokens' => $parts->tokenTaka * (int) $basket->tokens_per_taka_snapshot]);
        if ($return->tokens > 0) {
            $this->purse->giveBack($return, $basket->payer_user_id, $this->purse->lastDay($basketId, $byPatient ? null : $this->settings->int('tokens.returned_min_days')));
        }
        // The use is free again only when everything the coupon gave came back.
        if ($parts->couponTaka > 0 && (int) PerkReturn::query()->where('checkout_id', $basketId)->sum('coupon_taka') === $basket->coupon_discount_taka) {
            $this->coupons->free($basketId, 'returned');
        }
        $this->audit->audit('perk_return.made', $return, after: $return->only(['checkout_id', 'kind', 'tier_taka', 'coupon_taka', 'token_taka', 'tokens']));
    }

    private function couponIsThere(DiscountedBasket $basket, Checkout $row): bool
    {
        if ($row->coupon_discount_taka === 0 || $this->coupons->live($row->id) !== null) {
            return true;
        }
        $coupon = $this->coupons->again($basket);

        return $coupon !== null && CouponDesk::worth($coupon, $basket->listTaka) >= $row->coupon_discount_taka;
    }

    private function tokensAreThere(DiscountedBasket $basket, Checkout $row): bool
    {
        if ($row->tokens_spent === 0 || $this->purse->heldFor($row->id) === $row->tokens_spent) {
            return true;
        }
        $left = $row->subtotal_taka - $row->perk_discount_taka - $row->loyalty_discount_taka - $row->coupon_discount_taka;

        return $row->token_discount_taka <= self::mostIn($left, $this->settings->int('tokens.max_redeem_bp'))
            && $this->purse->free($row->payer_user_id, $row->id) >= $row->tokens_spent && ! $this->own->is($basket);
    }

    /** Rounded down: tokens never pay more than the setting says. */
    private static function mostIn(int $taka, int $bp): int
    {
        return intdiv($taka * $bp, self::FULL_BP);
    }
}
