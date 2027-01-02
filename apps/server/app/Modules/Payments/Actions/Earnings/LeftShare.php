<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Earnings;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Payments\Actions\Refunds\OpenRefund;
use App\Modules\Payments\Contracts\BookingDebt;
use App\Modules\Payments\Contracts\ConsultEnds;
use App\Modules\Payments\Contracts\DoctorPayees;
use App\Modules\Payments\Contracts\EarningHolds;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Support\ConsultMoney;
use App\Modules\Payments\Support\ConsultRefund;
use App\Modules\Payments\Support\HandRefundDesk;
use App\Modules\Payments\Support\MoneyNotices;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The doctor did not come, and the refund rule left a part of the share (`refunds.doctor_no_show_bp` below 100 %). Nobody earned it, so no job
 * moves it: one person says who gets it and why, a second one agrees (plan-WP-13 decision 37, departure of 29 Dec 2026). Neither may stand on
 * the side of the patient or of the doctor, whichever way it goes.
 */
final readonly class LeftShare
{
    /** `money_approvals.kind` */
    public const string KIND = 'left_share';

    public const string TO_PATIENT = 'patient';

    public const string TO_DOCTOR = 'doctor';

    public function __construct(
        private HandRefundDesk $desk,
        private DoctorPayees $doctors,
        private TwoPeople $people,
        private ConsultEnds $ends,
        private EarningHolds $holds,
        private OpenRefund $refund,
        private ReleaseEarning $release,
        private MoneyNotices $notices,
        private Clock $clock,
    ) {}

    /**
     * @param  self::TO_PATIENT|self::TO_DOCTOR  $to
     * @param  string  $why  10 letters or more
     *
     * @throws PaymentProblem nothing_waits, own_money, share_held, due_in_basket, waits_already (409)
     * @throws AuthorizationException
     */
    public function ask(User $by, string $earningId, string $to, string $why): MoneyApproval
    {
        return DB::transaction(function () use ($by, $earningId, $to, $why): MoneyApproval {
            [$debt, $money, $earning] = $this->lock($earningId, $to);
            $sides = $this->sides($money, $earning);
            foreach ($sides as $userId) {
                $this->people->assertNotOwn($by, $userId, $debt->personId);
            }

            return $this->people->ask(self::KIND, $earning->id, self::taka($money, $to), $by, $why, $to === self::TO_DOCTOR ? $sides[0] : $sides[1], $debt->personId, self::facts($money, $to));
        }, 3);
    }

    /**
     * @throws PaymentProblem nothing_waits, own_money, second_person_same, asker_may_not, share_held, due_in_basket (409)
     * @throws AuthorizationException
     */
    public function decide(User $by, MoneyApproval $asked, bool $agrees): void
    {
        $to = $asked->payload['to'] ?? null;
        $releasedTo = DB::transaction(function () use ($by, $asked, $agrees, $to): ?string {
            if (! $agrees) {
                // A no is always taken, whatever became of the share since.
                $this->people->decide($asked->id, $by, false);

                return null;
            }
            [$debt, $money, $earning] = $this->lock($asked->subject_id, is_string($to) ? $to : '');
            foreach ($this->sides($money, $earning) as $userId) {
                $this->people->assertMayAnswer($asked->requested_by, $by, $userId, $debt->personId);
                $this->people->assertAskerIsNotOwn($asked->requested_by, $userId, $debt->personId);
            }
            $row = $this->people->decide($asked->id, $by, true, $debt->personId);
            if (! is_string($to) || TwoPeople::hash($row->payload) !== TwoPeople::hash(self::facts($money, $to))) {
                throw new PaymentProblem('nothing_waits');
            }
            if ($to === self::TO_DOCTOR) {
                $this->release->release($earning);

                return $earning->doctor_id;
            }
            $this->giveBack($debt, $money, $row, $by);

            return null;
        }, 3);
        if ($releasedTo !== null) {
            $this->notices->doctor($releasedTo, MoneyNotices::EARNINGS_READY, DhakaTime::date($this->clock->now()));
        }
    }

    /** All that was left to the doctor, and nothing of what stays with us: that is for a refund by hand. What our discounts paid of it comes back to us. */
    private function giveBack(BookingDebt $debt, ConsultMoney $money, MoneyApproval $row, User $by): void
    {
        ['taka' => $taka, 'discounts' => $discounts] = $money->ofShareLeft();
        $rows = $this->refund->forConsult(new ConsultRefund(
            bookingId: $debt->bookingId, sourceType: 'refund_by_hand', sourceId: $row->id, reason: 'doctor_no_show', causeRef: $row->id, backTaka: $taka, ownBaseTaka: $taka,
            baseTaka: $money->priceTaka, weAlone: false, bp: HandRefundDesk::shareOf($taka, $money->patientPriceTaka()), toCard: $this->desk->goesToCard($debt),
            requestedBy: $row->requested_by, approvedBy: $by->id, needsSecond: true, snapshot: ['back_taka' => $taka, 'we_alone' => false, 'price_taka' => $money->priceTaka, 'left_share' => true],
            discounts: $discounts,
        ), $money);
        foreach ($rows as $one) {
            $this->desk->answerRequest($one->checkout_id, [$one]);
        }
    }

    /**
     * The payer, the booking and its money, in the order of every refund.
     *
     * @return array{0: BookingDebt, 1: ConsultMoney, 2: DoctorEarning}
     */
    private function lock(string $earningId, string $to): array
    {
        $bookingId = DoctorEarning::query()->findOr($earningId, static fn () => throw new NotFoundHttpException)->booking_id ?? throw new PaymentProblem('nothing_waits');
        [$debt, $money] = $this->desk->lock($bookingId);
        $earning = $money->earning;
        $isOpen = $earning !== null && $earning->id === $earningId && $earning->released_at === null && $earning->ended_at === null && $earning->release_at === null
            && $money->shareLeftTaka() > 0 && $money->ofShareLeft()['taka'] <= HandRefundDesk::leftTaka($money)
            && ($debt->refundBp === null || $debt->isSettled) && $this->ends->doctorAbsent([$bookingId]) !== [];
        if (! $isOpen) {
            throw new PaymentProblem('nothing_waits');
        }
        if ($to === self::TO_DOCTOR && $this->holds->of($bookingId)) {
            throw new PaymentProblem('share_held');
        }

        return [$debt, $money, $earning];
    }

    /** @return non-empty-list<string> the login of the doctor first, then those who paid */
    private function sides(ConsultMoney $money, DoctorEarning $earning): array
    {
        return [$this->doctors->of([$earning->doctor_id])[$earning->doctor_id]->userId, ...HandRefundDesk::payers($money)];
    }

    /** @return array{to: string, taka: int, share_taka?: int} the yes of the second person counts for this and nothing else */
    private static function facts(ConsultMoney $money, string $to): array
    {
        return ['to' => $to, 'taka' => self::taka($money, $to), ...($money->discountsLeft()->total() === 0 ? [] : ['share_taka' => $money->shareLeftTaka()])];
    }

    /** What the one who gets it will have. */
    private static function taka(ConsultMoney $money, string $to): int
    {
        return $to === self::TO_PATIENT ? $money->ofShareLeft()['taka'] : $money->shareLeftTaka();
    }
}
