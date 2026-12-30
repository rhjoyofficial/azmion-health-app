<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Payouts;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Payments\Contracts\DoctorPayee;
use App\Modules\Payments\Contracts\DoctorPayees;
use App\Modules\Payments\Contracts\DoctorPayouts;
use App\Modules\Payments\Contracts\PayoutAccount;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Support\LeftAccountChecks;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\PayoutChecks;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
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

    /** Who asks and who agrees. Reading the whole number takes the right to see the bank details of a doctor on top. */
    public const array KEYS = ['payments.withdrawals.decide', 'payments.payout_holds.lift'];

    public const string READS = 'doctors.bank_details.read';

    public function __construct(
        private DoctorPayees $doctors,
        private DoctorPayouts $payouts,
        private TwoPeople $people,
        private LeftAccountChecks $checks,
        private PayoutChecks $waits,
        private AuditLogger $audit,
        private Clock $clock,
    ) {}

    /**
     * @param  string  $note  how it was made sure that it is the doctor, 10 letters or more
     *
     * @throws PaymentProblem doctor_works_here, own_money, left_account_over, hold_own_recovery, payout_on_hold, left_account_phone_new, left_account_same, waits_already (409)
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
            // Whoever asked may have moved the number since.
            if (LeftAccountChecks::recovered($doctor, $this->people->loginIdsOf($asked->requested_by))) {
                throw new PaymentProblem('asker_may_not');
            }
            // Read under the lock of the doctor: the answer takes the number out of the row.
            $text = MoneyApproval::query()->findOrFail($asked->id)->account_enc;
            $row = $this->people->decide($asked->id, $by, true);
            if (TwoPeople::hash($row->payload) !== TwoPeople::hash(['account_changed_at' => self::since($doctor)])) {
                throw new PaymentProblem('nothing_waits');
            }
            $this->doctors->changeAccountOfOneWhoLeft($doctor->doctorId, PayoutAccount::read($text) ?? throw new LogicException("question {$row->id} waited without an account"));
        }, 3);
    }

    /**
     * The whole number of an account that waits, for whoever may ask or agree. One at a time, and each look is written down.
     *
     * @return array{method: string, holder: string, provider: string, branch: string|null, number: string}
     *
     * @throws PaymentProblem nothing_waits, own_money, hold_own_recovery (409)
     * @throws AuthorizationException
     */
    public function read(User $by, string $approvalId): array
    {
        Gate::forUser($by)->authorize(self::READS);
        if (! Gate::forUser($by)->any(self::KEYS)) {
            throw new AuthorizationException('The account of a doctor who has left is read by whoever may ask or agree.');
        }

        return DB::transaction(function () use ($by, $approvalId): array {
            $row = MoneyApproval::query()->where('kind', self::KIND)->lockForUpdate()->findOrFail($approvalId);
            if ($row->status !== 'pending' || $row->expires_at->lessThanOrEqualTo($this->clock->now())) {
                throw new PaymentProblem('nothing_waits');
            }
            $doctor = $this->doctors->of([$row->subject_id])[$row->subject_id];
            $this->people->assertNotOwn($by, $doctor->userId);
            if (LeftAccountChecks::recovered($doctor, $this->people->loginIdsOf($by->id))) {
                throw new PaymentProblem('hold_own_recovery');
            }
            $account = PayoutAccount::read($row->account_enc) ?? throw new LogicException("question {$row->id} waits without an account");
            $this->audit->audit('money_approval.account_read', $row, after: ['doctor_id' => $row->subject_id]);

            return $account->facts();
        }, 3);
    }

    private function changeable(User $by, string $doctorId): DoctorPayee
    {
        $doctor = $this->doctors->lock([$doctorId])[$doctorId] ?? throw new NotFoundHttpException;
        if (! $doctor->hasLeft) {
            throw new PaymentProblem('doctor_works_here');
        }
        $this->people->assertNotOwn($by, $doctor->userId);
        // Once the working data is gone no account is written back, whatever money comes late.
        if (! $this->doctors->hasWorkingData($doctorId) || ! $this->payouts->isOwedMoney($doctorId)) {
            throw new PaymentProblem('left_account_over');
        }
        $problem = $this->checks->problem($doctor, $this->people->loginIdsOf($by->id), $this->payouts->isStoppedAfterRecovery($doctorId), $this->waits->waitHours());
        if ($problem !== null) {
            throw new PaymentProblem($problem, facts: ['doctor' => $doctor->name]);
        }

        return $doctor;
    }

    private static function since(DoctorPayee $doctor): ?string
    {
        return $doctor->accountChangedAt?->utc()->format('Y-m-d H:i:s.u');
    }
}
