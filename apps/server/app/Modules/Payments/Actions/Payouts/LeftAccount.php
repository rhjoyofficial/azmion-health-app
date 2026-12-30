<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Payouts;

use App\Models\User;
use App\Modules\Payments\Contracts\DoctorPayee;
use App\Modules\Payments\Contracts\DoctorPayees;
use App\Modules\Payments\Contracts\DoctorPayouts;
use App\Modules\Payments\Contracts\PayoutAccount;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The account of a doctor who has left was wrong or is closed, and that login opens no page any more (plan-WP-13, "Departures of WP-13c"). Finance
 * types the new one and writes how the person was checked, a second person agrees. Then the waiting time of a new account runs, and the doctor
 * hears of it at the number we already had, so that a wrong change is noticed before money leaves.
 */
final readonly class LeftAccount
{
    /** `money_approvals.kind` */
    public const string KIND = 'left_account';

    public function __construct(private DoctorPayees $doctors, private DoctorPayouts $payouts, private TwoPeople $people) {}

    /**
     * @param  string  $note  how it was made sure that it is the doctor, 10 letters or more
     *
     * @throws PaymentProblem doctor_works_here, own_money, payout_on_hold, left_account_same, waits_already (409)
     * @throws AuthorizationException
     */
    public function ask(User $by, string $doctorId, PayoutAccount $account, string $note): MoneyApproval
    {
        return DB::transaction(function () use ($by, $doctorId, $account, $note): MoneyApproval {
            $doctor = $this->changeable($by, $doctorId);
            if ($account->isSameAs($doctor->account)) {
                throw new PaymentProblem('left_account_same');
            }

            // The number stands encrypted in the row while it waits, and nowhere else.
            return $this->people->ask(self::KIND, $doctorId, 0, $by, $note, $doctor->userId, payload: ['account_changed_at' => self::since($doctor)], account: $account->toText());
        }, 3);
    }

    /**
     * @throws PaymentProblem nothing_waits, own_money, second_person_same, asker_may_not and what ask() refuses (409)
     * @throws AuthorizationException
     */
    public function decide(User $by, MoneyApproval $asked, bool $agrees): void
    {
        DB::transaction(function () use ($by, $asked, $agrees): void {
            if (! $agrees) {
                // A no is always taken, whatever became of the doctor since.
                $this->people->decide($asked->id, $by, false);

                return;
            }
            $doctor = $this->changeable($by, $asked->subject_id);
            // Read under the lock of the doctor: the answer takes the number out of the row.
            $text = MoneyApproval::query()->findOrFail($asked->id)->account_enc;
            $row = $this->people->decide($asked->id, $by, true);
            if (TwoPeople::hash($row->payload) !== TwoPeople::hash(['account_changed_at' => self::since($doctor)])) {
                throw new PaymentProblem('nothing_waits');
            }
            $this->doctors->changeAccountOfOneWhoLeft($doctor->doctorId, PayoutAccount::read($text) ?? throw new LogicException("question {$row->id} waited without an account"));
        }, 3);
    }

    private function changeable(User $by, string $doctorId): DoctorPayee
    {
        $doctor = $this->doctors->lock([$doctorId])[$doctorId] ?? throw new NotFoundHttpException;
        if (! $doctor->hasLeft) {
            throw new PaymentProblem('doctor_works_here');
        }
        $this->people->assertNotOwn($by, $doctor->userId);
        // Number and second step were both changed: first finance speaks to the doctor and the stop is lifted.
        if ($this->payouts->isStoppedAfterRecovery($doctorId)) {
            throw new PaymentProblem('payout_on_hold', facts: ['doctor' => $doctor->name]);
        }

        return $doctor;
    }

    private static function since(DoctorPayee $doctor): ?string
    {
        return $doctor->accountChangedAt?->utc()->format('Y-m-d H:i:s.u');
    }
}
