<?php

declare(strict_types=1);

namespace App\Modules\Perks\Support;

use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Payments\Contracts\PerkTerms;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Perks\Actions\SaveCoupon;
use App\Modules\Perks\Actions\SaveStep;
use App\Modules\Perks\Models\Coupon;
use App\Modules\Perks\Models\LoyaltyTier;
use App\Modules\Perks\Models\PerkTier;
use Illuminate\Support\Collection;

/** The two kinds of requests of this module on the page where a second person answers. */
final readonly class AgreedTerms implements PerkTerms
{
    public function __construct(private SaveCoupon $coupon, private SaveStep $step) {}

    public function decide(User $by, MoneyApproval $asked, bool $agrees): void
    {
        $asked->kind === self::COUPON ? $this->coupon->decide($by, $asked, $agrees) : $this->step->decide($by, $asked, $agrees);
    }

    public function lines(iterable $asked): array
    {
        $asked = new Collection($asked);
        $ids = $asked->pluck('subject_id');
        $coupons = Coupon::query()->whereKey($ids)->get()->keyBy('id');
        $name = 'name_'.(app()->getLocale() === 'bn' ? 'bn' : 'en');
        $steps = LoyaltyTier::query()->whereKey($ids)->pluck($name, 'id')->union(PerkTier::query()->whereKey($ids)->pluck($name, 'id'));

        return $asked->mapWithKeys(static function (MoneyApproval $row) use ($coupons, $steps): array {
            $coupon = $coupons->get($row->subject_id);

            return [$row->id => $coupon instanceof Coupon
                ? Words::get('perks_admin.asked.coupon', ['code' => $coupon->code, 'discount' => PerkWords::discount($coupon->value_bp, $coupon->kind === 'fixed' ? $coupon->value_taka : $coupon->max_discount_taka), 'uses' => (int) ($row->payload['max_uses'] ?? 0)])
                : Words::get('perks_admin.asked.step', ['name' => (string) $steps->get($row->subject_id), 'discount' => PerkWords::discount((int) ($row->payload['discount_bp'] ?? 0), $row->payload['max_discount_taka'] ?? null)])];
        })->all();
    }
}
