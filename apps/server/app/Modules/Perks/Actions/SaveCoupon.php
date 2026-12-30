<?php

declare(strict_types=1);

namespace App\Modules\Perks\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Payments\Contracts\AskedTerms;
use App\Modules\Payments\Contracts\PerkTerms;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\TwoPeople;
use App\Modules\Perks\Models\Coupon;
use App\Modules\Perks\Support\CouponWords;
use App\Modules\Perks\Support\OfficeRights;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The office makes a discount code, switches it on and off, gives it more uses or another end (plan-WP-14 decision 8). Its terms never change:
 * other terms are another code. What the codes that one person switched on in 30 days can cost together, above
 * `money.two_person_threshold_taka`, is only asked for: a second person agrees first. The database holds the same rule (014010).
 *
 * Locks: the request (first), the coupon, the login of whoever switched it on.
 */
final readonly class SaveCoupon
{
    public function __construct(private TwoPeople $people, private CouponWords $words, private Clock $clock, private AuditLogger $audit) {}

    /**
     * A new code is off: switching it on is a step of its own.
     *
     * @param  array<string, mixed>  $terms  of SaveCouponRequest; without a code we make one
     *
     * @throws PaymentProblem coupon_code_taken, coupon_code_care (422)
     * @throws AuthorizationException
     */
    public function make(User $by, array $terms): Coupon
    {
        OfficeRights::change($by);
        $code = $terms['code'] ?? null;
        $code = is_string($code) ? $this->words->own($code) : $this->words->random();
        try {
            return DB::transaction(function () use ($by, $terms, $code): Coupon {
                $coupon = Coupon::query()->create([...$terms, 'code' => $code, 'is_active' => false, 'created_by' => $by->id])->refresh();
                $this->audit->audit('coupon.made', $coupon, after: self::facts($coupon));

                return $coupon;
            });
        } catch (UniqueConstraintViolationException) {
            throw new PaymentProblem('coupon_code_taken', 422, 'code');
        }
    }

    /**
     * @param  int|null  $uses  more uses than before; null: as many as it has
     * @return bool it is on; false: it waits for a second person
     *
     * @throws PaymentProblem coupon_is_on, coupon_over, coupon_fewer_uses, waits_already (409)
     * @throws AuthorizationException
     */
    public function switchOn(User $by, string $couponId, string $reason, ?int $uses = null): bool
    {
        OfficeRights::change($by);

        return DB::transaction(function () use ($by, $couponId, $reason, $uses): bool {
            // Held before they are read: the terms may change in this moment, and the same person may switch on another code.
            $coupon = $this->locked($couponId);
            $uses ??= (int) $coupon->max_uses;
            $this->assertPossible($coupon, $uses);
            $this->people->lockPayers([$by->id]);
            $cost = self::cost($coupon, $uses);
            if ($this->needsSecond($by, $coupon, $cost)) {
                $this->people->ask(PerkTerms::COUPON, $coupon->id, $cost, $by, $reason, payload: ['max_uses' => $uses]);

                return false;
            }
            $this->write($couponId, $uses, $by->id, $reason);

            return true;
        }, 3);
    }

    /** At once and alone: who has used it keeps the discount, nobody new gets it. */
    public function switchOff(User $by, string $couponId, string $reason): void
    {
        OfficeRights::change($by);
        DB::transaction(function () use ($couponId, $reason): void {
            $coupon = $this->locked($couponId);
            if ($coupon->is_active) {
                $coupon->update(['is_active' => false]);
                $this->audit->audit('coupon.off', $coupon, ['is_active' => true], ['is_active' => false], $reason);
            }
        }, 3);
    }

    /**
     * Another last day. It gives nobody a larger discount and no more uses, so one person is enough.
     *
     * @throws PaymentProblem coupon_end_first (422)
     */
    public function end(User $by, string $couponId, CarbonImmutable $end, string $reason): void
    {
        OfficeRights::change($by);
        DB::transaction(function () use ($couponId, $end, $reason): void {
            $coupon = $this->locked($couponId);
            if ($end->lessThanOrEqualTo($coupon->valid_from)) {
                throw new PaymentProblem('coupon_end_first', 422, 'valid_to');
            }
            $before = $coupon->valid_to;
            $coupon->update(['valid_to' => $end]);
            $this->audit->audit('coupon.end', $coupon, ['valid_to' => $before->toIso8601ZuluString()], ['valid_to' => $end->toIso8601ZuluString()], $reason);
        }, 3);
    }

    /**
     * The second person. What was asked for is on from the same moment, in the name of whoever asked.
     *
     * @throws PaymentProblem nothing_waits, second_person_same, asker_may_not, coupon_over, coupon_fewer_uses, coupon_is_on (409)
     * @throws AuthorizationException
     */
    public function decide(User $by, AskedTerms $asked, bool $agrees): void
    {
        OfficeRights::change($by);
        DB::transaction(function () use ($by, $asked, $agrees): void {
            $row = $this->people->decide($asked->id, $by, $agrees);
            if (! $agrees) {
                return;
            }
            $this->people->assertAskerMayStill($row->requested_by, ...OfficeRights::CHANGE);
            $uses = (int) ($row->payload['max_uses'] ?? 0);
            $this->assertPossible($this->locked($row->subject_id), $uses);
            $this->write($row->subject_id, $uses, $row->requested_by, $row->reason, $by->id);
        }, 3);
    }

    /** Uses times the largest discount of one use. */
    public static function cost(Coupon $coupon, int $uses): int
    {
        return $uses * ($coupon->kind === 'fixed' ? min((int) $coupon->value_taka, $coupon->max_discount_taka ?? (int) $coupon->value_taka) : (int) $coupon->max_discount_taka);
    }

    private function needsSecond(User $by, Coupon $coupon, int $cost): bool
    {
        if ($this->people->hasAgreed(PerkTerms::COUPON, $coupon->id, $cost)) {
            return false;
        }

        return $cost + (int) DB::scalar('SELECT perks_coupons_alone(?::uuid, ?::uuid)', [$by->id, $coupon->id]) > $this->people->threshold();
    }

    private function write(string $couponId, int $uses, string $switchedOnBy, string $reason, ?string $agreedBy = null): void
    {
        $coupon = $this->locked($couponId);
        $before = ['is_active' => $coupon->is_active, 'max_uses' => $coupon->max_uses];
        $coupon->update(['is_active' => true, 'max_uses' => $uses, 'switched_on_by' => $switchedOnBy]);
        $this->audit->audit('coupon.on', $coupon, $before, ['is_active' => true, 'max_uses' => $uses, 'agreed_by' => $agreedBy], $reason);
    }

    /** @throws PaymentProblem coupon_over, coupon_fewer_uses, coupon_is_on (409) */
    private function assertPossible(Coupon $coupon, int $uses): void
    {
        if ($coupon->valid_to->lessThanOrEqualTo($this->clock->now())) {
            throw new PaymentProblem('coupon_over');
        }
        if ($uses < (int) $coupon->max_uses) {
            throw new PaymentProblem('coupon_fewer_uses', field: 'max_uses');
        }
        if ($coupon->is_active && $uses === $coupon->max_uses) {
            throw new PaymentProblem('coupon_is_on');
        }
    }

    private function locked(string $couponId): Coupon
    {
        return Coupon::query()->whereKey($couponId)->lockForUpdate()->first() ?? throw new NotFoundHttpException;
    }

    /** @return array<string, mixed> */
    private static function facts(Coupon $coupon): array
    {
        return $coupon->only(['code', 'kind', 'value_bp', 'value_taka', 'max_discount_taka', 'min_spend_taka', 'applies_to', 'max_uses', 'max_uses_per_user', 'is_active']);
    }
}
