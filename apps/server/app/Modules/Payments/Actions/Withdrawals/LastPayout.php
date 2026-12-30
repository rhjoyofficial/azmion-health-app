<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Withdrawals;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Payments\Contracts\DoctorPayee;
use App\Modules\Payments\Contracts\DoctorPayees;
use App\Modules\Payments\Events\WithdrawalMoved;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\WithdrawalRequest;
use App\Modules\Payments\Support\DoctorBalance;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\PayoutChecks;
use App\Modules\Payments\Support\PayoutsUnderWay;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What a doctor who has left is still owed (plan-WP-13, "Departures of WP-13c"). That login opens no page of earnings any more, so finance starts
 * the payout and a second person agrees. It becomes an approved withdrawal: the batch with its own two people and the bank follow as always.
 * Only to the account on file. Less than the smallest payout stays where it is: that is a question for the accountant.
 */
final readonly class LastPayout
{
    /** `money_approvals.kind` */
    public const string KIND = 'last_payout';

    public function __construct(
        private DoctorPayees $doctors,
        private DoctorBalance $balance,
        private PayoutChecks $checks,
        private TwoPeople $people,
        private Postings $postings,
        private SettingsService $settings,
        private AuditLogger $audit,
        private Clock $clock,
    ) {}

    /**
     * @param  string  $note  10 letters or more
     *
     * @throws PaymentProblem doctor_works_here, own_money, last_payout_open, last_payout_too_small, waits_already and what PayoutChecks refuses (409)
     * @throws AuthorizationException
     */
    public function ask(User $by, string $doctorId, string $note): MoneyApproval
    {
        return DB::transaction(function () use ($by, $doctorId, $note): MoneyApproval {
            [$doctor, $ready] = $this->payable($by, $doctorId);

            return $this->people->ask(self::KIND, $doctorId, $ready, $by, $note, $doctor->userId, payload: $this->facts($doctor, $ready));
        }, 3);
    }

    /**
     * @throws PaymentProblem nothing_waits, second_person_same, asker_may_not and what ask() refuses (409)
     * @throws AuthorizationException
     */
    public function decide(User $by, MoneyApproval $asked, bool $agrees): void
    {
        DB::transaction(function () use ($by, $asked, $agrees): void {
            if (! $agrees) {
                // A no is always taken, whatever became of the account since.
                $this->people->decide($asked->id, $by, false);

                return;
            }
            [$doctor, $ready] = $this->payable($by, $asked->subject_id);
            $row = $this->people->decide($asked->id, $by, true);
            $taka = $row->amount_taka;
            // More may have become ready: that waits for the next question. Less, or another account: nobody has looked at that.
            if ($ready < $taka || TwoPeople::hash($row->payload) !== TwoPeople::hash($this->facts($doctor, $taka))) {
                throw new PaymentProblem('nothing_waits');
            }
            $this->write($by, $doctor, $taka, $ready);
        }, 3);
    }

    private function write(User $by, DoctorPayee $doctor, int $taka, int $ready): void
    {
        $request = WithdrawalRequest::query()->create(['doctor_id' => $doctor->doctorId, 'amount_taka' => $taka, 'available_at_request_taka' => $ready,
            'minimum_taka_snapshot' => $this->minimum(), 'status' => 'requested']);
        $entryId = $this->postings->withdrawalApproved($request->id, $doctor->doctorId, $taka, $by->id);
        $request->forceFill(['status' => 'approved', 'decided_by' => $by->id, 'decided_at' => $this->clock->now(), 'approval_entry_id' => $entryId])->save();
        $this->audit->audit('withdrawal.last_payout', $request, after: ['status' => 'approved', 'doctor_id' => $doctor->doctorId, 'amount_taka' => $taka, 'ready_taka' => $ready]);
        WithdrawalMoved::afterCommit($request->id);
    }

    /** @return array{0: DoctorPayee, 1: int} the doctor and what is ready, both held */
    private function payable(User $by, string $doctorId): array
    {
        $doctor = $this->doctors->lock([$doctorId])[$doctorId] ?? throw new NotFoundHttpException;
        if (! $doctor->hasLeft) {
            throw new PaymentProblem('doctor_works_here');
        }
        if (WithdrawalRequest::query()->where('doctor_id', $doctorId)->whereIn('status', PayoutsUnderWay::OPEN)->exists()) {
            throw new PaymentProblem('last_payout_open', facts: ['doctor' => $doctor->name]);
        }
        $this->checks->assertMayPay($by, $doctor);
        $ready = $this->balance->holdReady($doctorId);
        if ($ready < $this->minimum()) {
            throw new PaymentProblem('last_payout_too_small', facts: ['minimum_taka' => $this->minimum()]);
        }

        return [$doctor, $ready];
    }

    private function minimum(): int
    {
        return $this->settings->int('payouts.min_withdrawal_taka');
    }

    /** @return array{taka: int, account_changed_at: string|null} the yes of the second person counts for this and nothing else */
    private function facts(DoctorPayee $doctor, int $taka): array
    {
        return ['taka' => $taka, 'account_changed_at' => $doctor->accountChangedAt?->utc()->format('Y-m-d H:i:s.u')];
    }
}
