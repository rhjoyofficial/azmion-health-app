<?php

declare(strict_types=1);

namespace App\Modules\Perks\Support;

use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Doctors\Support\BookedWith;
use App\Modules\Doctors\Support\DoctorChoices;
use App\Modules\Payments\Contracts\AskedTerms;
use App\Modules\Payments\Contracts\PerkTerms;
use App\Modules\Perks\Actions\SaveCoupon;
use App\Modules\Perks\Actions\SaveEarnRule;
use App\Modules\Perks\Actions\SaveStep;
use App\Modules\Perks\Models\Coupon;
use App\Modules\Perks\Models\LoyaltyTier;
use App\Modules\Perks\Models\PerkTier;
use App\Modules\Perks\Models\TokenEarnRule;
use Illuminate\Support\Collection;

/** The three kinds of requests of this module on the page where a second person answers. */
final readonly class AgreedTerms implements PerkTerms
{
    public function __construct(private SaveCoupon $coupon, private SaveStep $step, private SaveEarnRule $rule, private BookedWith $doctors) {}

    public function decide(User $by, AskedTerms $asked, bool $agrees): void
    {
        match ($asked->kind) {
            self::COUPON => $this->coupon->decide($by, $asked, $agrees),
            self::RULE => $this->rule->decide($by, $asked, $agrees),
            default => $this->step->decide($by, $asked, $agrees),
        };
    }

    public function lines(iterable $asked): array
    {
        $asked = new Collection($asked);
        $ids = $asked->pluck('subjectId');
        $coupons = Coupon::query()->whereKey($ids)->get()->keyBy('id');
        $rules = TokenEarnRule::query()->whereKey($ids)->get()->keyBy('id');
        $doctors = $this->doctors->doctors(array_values($rules->pluck('doctor_id')->filter()->unique()->all()));
        $specialities = DoctorChoices::specialityNames(array_values($rules->pluck('speciality_id')->filter()->unique()->all()));
        $name = 'name_'.(app()->getLocale() === 'bn' ? 'bn' : 'en');
        $steps = LoyaltyTier::query()->whereKey($ids)->pluck($name, 'id')->union(PerkTier::query()->whereKey($ids)->pluck($name, 'id'));

        return $asked->mapWithKeys(static function (AskedTerms $row) use ($coupons, $rules, $steps, $doctors, $specialities): array {
            $coupon = $coupons->get($row->subjectId);
            $rule = $rules->get($row->subjectId);

            return [$row->id => match (true) {
                $rule instanceof TokenEarnRule => Words::get('perks_admin.asked.rule', ['name' => $rule->name, 'gives' => PerkWords::gives($rule),
                    'whom' => PerkWords::whom($rule, $doctors[(string) $rule->doctor_id]['name'] ?? null, $specialities[(string) $rule->speciality_id] ?? null), 'priority' => $rule->priority]),
                $coupon instanceof Coupon => Words::get('perks_admin.asked.coupon', ['code' => $coupon->code, 'discount' => PerkWords::discount($coupon->value_bp, $coupon->kind === 'fixed' ? $coupon->value_taka : $coupon->max_discount_taka), 'uses' => (int) ($row->payload['max_uses'] ?? 0)]),
                default => Words::get('perks_admin.asked.step', ['name' => (string) $steps->get($row->subjectId), 'discount' => PerkWords::discount((int) ($row->payload['discount_bp'] ?? 0), $row->payload['max_discount_taka'] ?? null)]),
            }];
        })->all();
    }
}
