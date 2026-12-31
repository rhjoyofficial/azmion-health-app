<?php

declare(strict_types=1);

namespace App\Modules\Perks\Actions;

use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Payments\Contracts\PerkTerms;
use App\Modules\Payments\Support\TwoPeople;
use App\Modules\Perks\Http\Support\PerkOffice;
use App\Modules\Perks\Models\Coupon;
use App\Modules\Perks\Support\OfficeRights;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The discount codes, newest first, by cursor: what each one gives, how often it was used, and what it can cost. Counts, never a name. */
final readonly class ListCoupons
{
    /** The consult in the sentence that says what a code costs us. */
    private const int EXAMPLE_TAKA = 500;

    public function __construct(private SettingsService $settings, private TwoPeople $people, private Clock $clock) {}

    /**
     * @return array<string, mixed> CouponsPage
     *
     * @throws InvalidListQuery 422
     */
    public function handle(User $viewer, Request $request): array
    {
        $now = $this->clock->now();
        $page = ListQuery::from($request)->defaultSort('-created_at')->cursor(Coupon::query());
        $mayChange = OfficeRights::may($viewer);

        return ['coupons' => ['data' => $this->rows(new Collection($page->data), $mayChange, $now), 'meta' => $page->meta],
            'makeUrl' => $mayChange ? PerkOffice::COUPONS : null, 'isPaused' => ! $this->settings->bool('coupons.enabled'),
            'today' => DhakaTime::date($now), 'aloneUpToTaka' => $this->people->threshold(), 'example' => $this->example()];
    }

    /**
     * @param  Collection<int, Coupon>  $coupons
     * @return list<array<string, mixed>> of CouponRow
     */
    private function rows(Collection $coupons, bool $mayChange, CarbonImmutable $now): array
    {
        $ids = $coupons->map(static fn (Coupon $coupon): string => $coupon->id);
        $used = DB::table('coupon_redemptions')->whereIn('coupon_id', $ids)->whereNull('reversed_at')->groupBy('coupon_id')
            ->selectRaw('coupon_id, count(*) AS uses, sum(discount_taka) AS taka')->get()->keyBy('coupon_id');
        $waits = $this->people->waiting(PerkTerms::COUPON, array_values($ids->all()));

        return array_values($coupons->map(static function (Coupon $coupon) use ($used, $waits, $mayChange, $now): array {
            $isOver = $coupon->valid_to->lessThanOrEqualTo($now);
            $isWaiting = isset($waits[$coupon->id]);
            $url = static fn (bool $may, string $way): ?string => $mayChange && $may ? PerkOffice::COUPONS."/{$coupon->id}/{$way}" : null;

            return ['id' => $coupon->id, 'code' => $coupon->code, 'state' => match (true) {
                $isOver => 'over',
                $coupon->is_active => 'on',
                default => 'off',
            }, 'isWaiting' => $isWaiting, 'takaOff' => $coupon->value_taka, 'percentBp' => $coupon->value_bp, 'mostTaka' => $coupon->max_discount_taka,
                'minSpendTaka' => $coupon->min_spend_taka, 'appliesTo' => array_values(array_intersect(PerkOffice::PURPOSES, $coupon->applies_to)),
                'from' => DhakaTime::date($coupon->valid_from), 'until' => DhakaTime::date($coupon->valid_to->subMicrosecond()),
                'uses' => (int) ($used->get($coupon->id)->uses ?? 0), 'mostUses' => $coupon->max_uses, 'usesEach' => $coupon->max_uses_per_user,
                'givenTaka' => (int) ($used->get($coupon->id)->taka ?? 0), 'canCostTaka' => $coupon->max_uses === null ? null : SaveCoupon::cost($coupon, $coupon->max_uses),
                'onUrl' => $url(! $isOver && ! $isWaiting && ! $coupon->is_active, 'on'), 'offUrl' => $url($coupon->is_active, 'off'),
                'usesUrl' => $url(! $isOver && ! $isWaiting && $coupon->is_active, 'uses'), 'endUrl' => $url(true, 'end')];
        })->all());
    }

    /**
     * What we would give away on one consult: the best step of today, and the largest share in tokens. The page adds the new code.
     *
     * @return array{listTaka: int, stepTaka: int, tokensBp: int, ourTaka: int}
     */
    private function example(): array
    {
        $most = static fn (string $table): int => (int) DB::table($table)->where('is_active', true)
            ->selectRaw('max(least(discount_bp::bigint * ? / 10000, coalesce(max_discount_taka, ?))) AS taka', [self::EXAMPLE_TAKA, self::EXAMPLE_TAKA])->value('taka');
        $steps = [$this->settings->bool('perks.enabled') ? $most('perk_tiers') : 0, $this->settings->bool('loyalty.enabled') ? $most('loyalty_tiers') : 0];

        return ['listTaka' => self::EXAMPLE_TAKA, 'stepTaka' => $this->settings->bool('loyalty.stack_with_perk') ? array_sum($steps) : max($steps),
            'tokensBp' => $this->settings->int('tokens.max_redeem_bp'), 'ourTaka' => intdiv(self::EXAMPLE_TAKA * $this->settings->int('payments.platform_fee_bp'), 10000)];
    }
}
