<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Database\Casts\Bytea;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\Refund;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The second pair of eyes, one rule for all money (plan-WP-13 decisions 26 and 44): who asks, who agrees and who gets the money are three
 * different people, and neither of the first two stands on the side of the third. People are compared by login and by phone number: one
 * person may have a staff login and a patient login. The database asks the same again (users_same_person).
 */
final class TwoPeople
{
    public const int DAYS = 7;

    public function __construct(
        private readonly SettingsService $settings,
        private readonly PersonAccess $access,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** A sum above this needs the second person. */
    public function threshold(): int
    {
        return $this->settings->int('money.two_person_threshold_taka');
    }

    /**
     * Is a refund by hand of this sum, together with those of the last 24 hours for the same payer, above the threshold? Ten times 1,900 is.
     * The caller holds the row of the payer, so that two at once do not both read the sum of before.
     */
    public function handRefundNeedsSecond(string $payerId, int $taka): bool
    {
        $before = (int) Refund::query()->join('checkouts', 'checkouts.id', '=', 'refunds.checkout_id')->where('checkouts.payer_user_id', $payerId)
            ->whereIn('refunds.reason_code', ['complaint', 'admin'])->whereIn('refunds.status', RefundStatus::LIVE)
            ->where('refunds.created_at', '>', $this->clock->now()->subDay())->sum('refunds.amount_taka');

        return $before + $taka > $this->threshold();
    }

    /**
     * Nobody handles money for themselves or for their own side.
     *
     * @param  string|null  $personId  the patient the money was for, when that is another person than the one who gets it
     *
     * @throws PaymentProblem own_money (409)
     */
    public function assertNotOwn(User $actor, string $beneficiaryId, ?string $personId = null): void
    {
        $persons = DB::table('persons')->where('user_id', $beneficiaryId)->pluck('id')->push($personId)->filter()->unique();
        $isOwn = $this->isSamePerson($actor->id, $beneficiaryId)
            || $persons->contains(fn (string $id): bool => $this->access->anyBasis($actor, $id) !== null || $this->isOnSide($actor, $id));
        if ($isOwn) {
            throw new PaymentProblem('own_money');
        }
    }

    /**
     * @throws PaymentProblem own_money, second_person_same (409)
     */
    public function assertThree(string $askedBy, User $decides, string $beneficiaryId, ?string $personId = null): void
    {
        if ($this->isSamePerson($askedBy, $decides->id)) {
            throw new PaymentProblem('second_person_same');
        }
        $this->assertNotOwn($decides, $beneficiaryId, $personId);
        $this->assertNotOwn(User::query()->findOrFail($askedBy), $beneficiaryId, $personId);
    }

    /**
     * Asks a second person. One request per thing waits at a time.
     *
     * @param  string  $kind  a word of `money_approvals.kind`
     * @param  array<string, mixed>|null  $payload  what exactly is asked for; the agreement counts for this and nothing else
     *
     * @throws PaymentProblem own_money, waits_already (409)
     */
    public function ask(string $kind, string $subjectId, int $taka, User $by, string $reason, ?string $beneficiaryId = null, ?string $personId = null, ?array $payload = null): MoneyApproval
    {
        if ($beneficiaryId !== null) {
            $this->assertNotOwn($by, $beneficiaryId, $personId);
        }

        $now = $this->clock->now();
        try {
            return DB::transaction(function () use ($kind, $subjectId, $taka, $by, $reason, $beneficiaryId, $payload, $now): MoneyApproval {
                MoneyApproval::query()->where('kind', $kind)->where('subject_id', $subjectId)->where('status', 'pending')->where('expires_at', '<=', $now)->update(['status' => 'expired']);
                $row = MoneyApproval::query()->create([
                    'kind' => $kind, 'subject_id' => $subjectId, 'amount_taka' => $taka, 'beneficiary_user_id' => $beneficiaryId, 'reason' => $reason,
                    'payload' => $payload, 'payload_hash' => Bytea::literal(self::hash($payload)), 'requested_by' => $by->id, 'status' => 'pending',
                    'expires_at' => $now->addDays(self::DAYS),
                ]);
                $this->audit->audit('money_approval.asked', $row, after: ['kind' => $kind, 'subject_id' => $subjectId, 'amount_taka' => $taka, 'status' => 'pending'], reason: $reason);

                return $row;
            });
        } catch (UniqueConstraintViolationException) {
            throw new PaymentProblem('waits_already');
        }
    }

    /**
     * The second person answers. Inside the transaction that then does what was asked for, under the locks of that thing.
     *
     * @throws PaymentProblem nothing_waits, own_money, second_person_same (409)
     */
    public function decide(string $approvalId, User $by, bool $agrees, ?string $personId = null): MoneyApproval
    {
        $row = MoneyApproval::query()->whereKey($approvalId)->lockForUpdate()->first();
        if ($row === null || $row->status !== 'pending' || $row->expires_at->lessThanOrEqualTo($this->clock->now())) {
            throw new PaymentProblem('nothing_waits');
        }
        if ($row->beneficiary_user_id !== null) {
            $this->assertThree($row->requested_by, $by, $row->beneficiary_user_id, $personId);
        } elseif ($this->isSamePerson($row->requested_by, $by->id)) {
            throw new PaymentProblem('second_person_same');
        }
        $row->forceFill(['status' => $agrees ? 'approved' : 'refused', 'decided_by' => $by->id, 'decided_at' => $this->clock->now()])->save();
        $this->audit->audit('money_approval.'.$row->status, $row, ['status' => 'pending'], ['status' => $row->status, 'kind' => $row->kind, 'subject_id' => $row->subject_id]);

        return $row;
    }

    public function isSamePerson(string $one, string $other): bool
    {
        return (bool) DB::scalar('SELECT users_same_person(?::uuid, ?::uuid)', [$one, $other]);
    }

    /** Asks for the scope of money: a caregiver who may pay is on the side of the patient. */
    private function isOnSide(User $actor, string $personId): bool
    {
        return $this->access->basis($actor, $personId, Scope::Payments) !== null;
    }

    /**
     * The fingerprint of what was asked for: the caller compares it before it does it.
     *
     * @param  array<string, mixed>|null  $payload
     */
    public static function hash(?array $payload): string
    {
        if ($payload !== null) {
            ksort($payload);
        }

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), binary: true);
    }
}
