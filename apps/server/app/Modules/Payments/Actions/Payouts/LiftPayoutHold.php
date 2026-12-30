<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Payouts;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Payments\Contracts\DoctorPayee;
use App\Modules\Payments\Contracts\DoctorPayees;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\PayoutHold;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The payouts of a doctor go on (plan-WP-13 decision 44): one person asks, having spoken to the doctor, a second one agrees. After a change of
 * number and second step, whoever did one of the two takes no part: else one person could open a login for themselves and then its money.
 */
final readonly class LiftPayoutHold
{
    /** `money_approvals.kind` */
    public const string KIND = 'payout_hold_lift';

    public function __construct(private DoctorPayees $doctors, private TwoPeople $people, private AuditLogger $audit, private Clock $clock) {}

    /**
     * @param  string  $note  how it was made sure that it is the doctor, 10 letters or more
     *
     * @throws PaymentProblem nothing_waits, own_money, hold_own_recovery, waits_already (409)
     * @throws AuthorizationException
     */
    public function ask(User $by, string $doctorId, string $note): MoneyApproval
    {
        return DB::transaction(function () use ($by, $doctorId, $note): MoneyApproval {
            [$doctor, $holds] = $this->locked($doctorId);
            $this->assertDidNotRecover($by, $doctor, $holds);

            // No sum: what waits for this doctor changes from day to day.
            return $this->people->ask(self::KIND, $doctorId, 0, $by, $note, $doctor->userId, payload: $this->facts($holds));
        }, 3);
    }

    /**
     * @throws PaymentProblem nothing_waits, own_money, second_person_same, asker_may_not, hold_own_recovery (409)
     * @throws AuthorizationException
     */
    public function decide(User $by, MoneyApproval $asked, bool $agrees): void
    {
        DB::transaction(function () use ($by, $asked, $agrees): void {
            [$doctor, $holds] = $this->locked($asked->subject_id);
            $row = $this->people->decide($asked->id, $by, $agrees);
            if (! $agrees) {
                return;
            }
            $this->assertDidNotRecover($by, $doctor, $holds);
            // A hold that came after the question was not looked at by whoever asked.
            if (TwoPeople::hash($row->payload) !== TwoPeople::hash($this->facts($holds))) {
                throw new PaymentProblem('nothing_waits');
            }
            foreach ($holds as $hold) {
                $hold->forceFill(['lifted_at' => $this->clock->now(), 'lifted_by' => $by->id, 'lift_note' => $row->reason])->save();
                $this->audit->audit('payout_hold.lifted', $hold, after: ['lifted_at' => $hold->lifted_at, 'doctor_id' => $hold->doctor_id, 'kind' => $hold->reason]);
            }
        }, 3);
    }

    /** @return array{0: DoctorPayee, 1: Collection<int, PayoutHold>} */
    private function locked(string $doctorId): array
    {
        $doctor = $this->doctors->lock([$doctorId])[$doctorId] ?? throw new NotFoundHttpException;
        $holds = PayoutHold::query()->where('doctor_id', $doctorId)->whereNull('lifted_at')->orderBy('id')->get();
        if ($holds->isEmpty()) {
            throw new PaymentProblem('nothing_waits');
        }

        return [$doctor, $holds];
    }

    /** @param Collection<int, PayoutHold> $holds */
    private function assertDidNotRecover(User $by, DoctorPayee $doctor, Collection $holds): void
    {
        if (! $holds->contains('reason', PayoutHold::RECOVERY)) {
            return;
        }
        foreach ($doctor->recoveredBy as $userId) {
            if ($this->people->isSamePerson($userId, $by->id)) {
                throw new PaymentProblem('hold_own_recovery');
            }
        }
    }

    /**
     * @param  Collection<int, PayoutHold>  $holds
     * @return array{holds: string}
     */
    private function facts(Collection $holds): array
    {
        return ['holds' => $holds->pluck('id')->implode(',')];
    }
}
