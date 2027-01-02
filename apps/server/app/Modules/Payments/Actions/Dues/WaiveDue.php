<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Dues;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Support\MoneyNotices;
use App\Modules\Payments\Support\MoneyRights;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Finance lets go of what a patient still owes (plan-WP-13 decision 33, AD-75): with a reason, never for the own side, and above the sum of
 * one person it is only asked for. A due that lies in a basket at the bank is left alone: it may be paid this minute.
 *
 * Locks: the login that owes (2), the due (10), the books (15).
 */
final class WaiveDue
{
    /** `money_approvals.kind` */
    public const string KIND = 'due_waiver';

    public function __construct(private readonly TwoPeople $people, private readonly Postings $postings, private readonly MoneyNotices $notices, private readonly AuditLogger $audit) {}

    /**
     * @param  string  $reason  10 letters or more
     * @return bool it is done; false: it waits for a second person
     *
     * @throws PaymentProblem nothing_waits, due_in_basket, own_money, waits_already (409)
     * @throws AuthorizationException
     */
    public function handle(User $by, string $dueId, string $reason): bool
    {
        Gate::forUser($by)->authorize(MoneyRights::OF_KIND[self::KIND]);

        return DB::transaction(function () use ($by, $dueId, $reason): bool {
            $due = $this->locked($dueId);
            $this->people->assertNotOwn($by, $due->payer_user_id, $due->person_id);
            $this->assertOpen($due);
            if ($this->people->needsSecond($due->payer_user_id, $due->owed_taka)) {
                $this->people->ask(self::KIND, $due->id, $due->owed_taka, $by, $reason, $due->payer_user_id, $due->person_id, self::facts($due));

                return false;
            }
            $this->write($due, $reason, $by->id);

            return true;
        }, 3);
    }

    /**
     * The second person.
     *
     * @throws PaymentProblem nothing_waits, due_in_basket, own_money, second_person_same, asker_may_not (409)
     * @throws AuthorizationException
     */
    public function decide(User $by, MoneyApproval $asked, bool $agrees): void
    {
        DB::transaction(function () use ($by, $asked, $agrees): void {
            $due = $this->locked($asked->subject_id);
            $row = $this->people->decide($asked->id, $by, $agrees, $due->person_id);
            if (! $agrees) {
                return;
            }
            $this->assertOpen($due);
            // A refund may have made it smaller since.
            if (TwoPeople::hash($row->payload) !== TwoPeople::hash(self::facts($due))) {
                throw new PaymentProblem('nothing_waits');
            }
            $this->write($due, $row->reason, $row->requested_by, $by->id);
        }, 3);
    }

    private function write(PatientDue $due, string $reason, string $waivedBy, ?string $agreedBy = null): void
    {
        $taka = $due->owed_taka;
        $entryId = $this->postings->dueWaived($due->id, $due->payer_user_id, $taka, $waivedBy);
        $due->forceFill(['status' => 'waived', 'waived_by' => $waivedBy, 'waive_reason' => $reason, 'settled_entry_id' => $entryId])->save();
        $this->audit->audit('due.waived', $due, ['status' => 'open'], ['status' => 'waived', 'taka' => $taka, 'agreed_by' => $agreedBy]);
        [$userId, $id] = [$due->payer_user_id, $due->id];
        DB::afterCommit(fn () => $this->notices->wallet($userId, MoneyNotices::DUE_WAIVED, $id, 'patient_due'));
    }

    /** @throws PaymentProblem nothing_waits, due_in_basket (409) */
    private function assertOpen(PatientDue $due): void
    {
        if ($due->status !== 'open') {
            throw new PaymentProblem('nothing_waits');
        }
        if ($due->in_checkout_id !== null) {
            throw new PaymentProblem('due_in_basket');
        }
    }

    private function locked(string $dueId): PatientDue
    {
        $payerId = PatientDue::query()->whereKey($dueId)->value('payer_user_id');
        $this->people->lockPayers([is_string($payerId) ? $payerId : throw new NotFoundHttpException]);

        return PatientDue::query()->whereKey($dueId)->lockForUpdate()->first() ?? throw new NotFoundHttpException;
    }

    /** @return array{taka: int} */
    private static function facts(PatientDue $due): array
    {
        return ['taka' => $due->owed_taka];
    }
}
