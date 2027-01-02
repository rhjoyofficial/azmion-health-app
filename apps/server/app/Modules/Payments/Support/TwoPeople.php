<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Database\Casts\Bytea;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\WalletAdjustment;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * The second pair of eyes, one rule for all money (plan-WP-13 decisions 26 and 44): who asks, who agrees and who gets the money are three
 * different people, and neither of the first two stands on the side of the third. People are compared by login and by phone number: one
 * human may have a staff login and a patient login, and family and caregiver links hang on the patient login. So on both ends every login
 * with that phone number counts, whatever its state:
 *
 * - The side of the money: every record of whoever gets it, everybody they manage in a family (two parents of one child are one side;
 *   whom they only care for is not theirs), and the patient the money was for.
 * - Nobody who asks or agrees may stand by one of these people, with any of their logins (PersonAccess::standsBy).
 *
 * Whoever asked must still be allowed to ask when somebody agrees, up to seven days later (MoneyRights).
 *
 * What nobody sees: a second phone number of the same human, and a login that was erased (its number is gone). The database compares the
 * people again (users_same_person), but it knows nothing of families: that part is asked here only.
 */
final class TwoPeople
{
    public const int DAYS = 7;

    public function __construct(
        private readonly SettingsService $settings,
        private readonly PersonAccess $access,
        private readonly Families $families,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** A sum above this needs the second person. */
    public function threshold(): int
    {
        return $this->settings->int('money.two_person_threshold_taka');
    }

    /**
     * Is this sum, together with what people of ours gave to the same payer in the last 24 hours, above the threshold? Ten times 1,900 is.
     * Counted are refunds by hand, what the office gave above the rule when it cancelled or overruled a no-show, wallets changed by hand (up
     * and down) and dues that were let go: all in one sum, for each of them. What a rule gave is not counted.
     * A sum of 0 never needs a second person, whatever went before: no money leaves, and no row could wait for the answer.
     * Row 2 of the lock order: the caller has called lockPayers(), so that two at once do not both read the sum of before.
     */
    public function needsSecond(string $payerId, int $taka): bool
    {
        if ($taka <= 0) {
            return false;
        }
        $since = $this->clock->now()->subDay();
        $before = (int) Refund::query()->join('checkouts', 'checkouts.id', '=', 'refunds.checkout_id')->where('checkouts.payer_user_id', $payerId)
            ->whereIn('refunds.status', RefundStatus::LIVE)->where('refunds.created_at', '>', $since)
            ->where(static fn ($query) => $query->whereIn('refunds.reason_code', ['complaint', 'admin'])
                // A no leaves a refund by the rule: its share is the one of the rule.
                ->orWhere(static fn ($gift) => $gift->whereIn('refunds.reason_code', array_keys(MoneyRights::OF_GIFT))
                    ->whereRaw("refunds.fraction_bp > (refunds.rule_snapshot->>'rule_bp')::int")))
            ->sum('refunds.amount_taka')
            + (int) WalletAdjustment::query()->where('user_id', $payerId)->where('created_at', '>', $since)->sum('amount_taka')
            // Nothing writes a waived due any more, so its last change is that moment.
            + (int) PatientDue::query()->where('payer_user_id', $payerId)->where('status', 'waived')->where('updated_at', '>', $since)->sum('owed_taka');

        return $before + $taka > $this->threshold();
    }

    /**
     * Holds the logins that get money, before the booking and the money rows. Written without a change: a row that is only locked does not
     * stop the later one at REPEATABLE READ.
     *
     * @param  array<int, string>  $userIds
     */
    public function lockPayers(array $userIds): void
    {
        $userIds = array_values(array_unique($userIds));
        sort($userIds, SORT_STRING);
        foreach ($userIds as $id) {
            DB::update('UPDATE users SET status = status WHERE id = ?', [$id]);
        }
    }

    /**
     * Nobody handles money for themselves or for their own side: own record, managed child, caregiver, whatever was shared.
     *
     * @param  string|null  $personId  the patient the money was for, when that is another person than the one who gets it
     *
     * @throws PaymentProblem own_money (409)
     */
    public function assertNotOwn(User $actor, string $beneficiaryId, ?string $personId = null): void
    {
        if ($this->isOwn($actor, $beneficiaryId, $personId)) {
            throw new PaymentProblem('own_money');
        }
    }

    /** The question of assertNotOwn() as yes or no. */
    public function isOwn(User $actor, string $beneficiaryId, ?string $personId = null): bool
    {
        $theirs = $this->loginsOf($beneficiaryId)->modelKeys();
        $persons = DB::table('persons')->whereIn('user_id', $theirs)->pluck('id')->merge($this->families->managedInRows($theirs))->push($personId)->filter()->unique();
        // Read now, not what this request has read before: a link may have been made since.
        $this->access->forget();

        return $this->isSamePerson($actor->id, $beneficiaryId)
            || $this->loginsOf($actor->id)->contains(fn (User $login): bool => $persons->contains(fn (string $id): bool => $this->access->standsBy($login, $id)));
    }

    /**
     * Whoever asked for this may still ask for it: an account that works, with its rights. Asked when somebody agrees; a no is always taken.
     *
     * @throws PaymentProblem asker_may_not (409)
     */
    public function assertAskerMayStill(string $askedBy, string ...$keys): void
    {
        if (! MoneyRights::holds($askedBy, ...$keys)) {
            throw new PaymentProblem('asker_may_not');
        }
    }

    /**
     * May this one answer? Only the one who answers is asked about: a no must always be possible, whatever became of the asker, or the
     * patient waits for ever. For a yes assertAskerIsNotOwn() and assertAskerMayStill() come on top.
     *
     * @param  string|null  $askedBy  null: nobody knows
     *
     * @throws PaymentProblem own_money, second_person_same (409)
     */
    public function assertMayAnswer(?string $askedBy, User $decides, string $beneficiaryId, ?string $personId = null): void
    {
        if ($askedBy !== null && $this->isSamePerson($askedBy, $decides->id)) {
            throw new PaymentProblem('second_person_same');
        }
        $this->assertNotOwn($decides, $beneficiaryId, $personId);
    }

    /**
     * Whoever asked may have come to the side of the money since.
     *
     * @throws PaymentProblem own_money, asker_may_not (409): nobody knows who asked, so nobody stands behind it
     */
    public function assertAskerIsNotOwn(?string $askedBy, string $beneficiaryId, ?string $personId = null): void
    {
        $asker = $askedBy === null ? null : User::query()->find($askedBy);
        $this->assertNotOwn($asker ?? throw new PaymentProblem('asker_may_not'), $beneficiaryId, $personId);
    }

    /**
     * Asks a second person. One request per thing waits at a time.
     *
     * @param  string  $kind  a word of `money_approvals.kind`
     * @param  array<string, mixed>|null  $payload  what exactly is asked for; the agreement counts for this and nothing else
     * @param  string|null  $account  the new account of a doctor who has left (LeftAccount): encrypted, and gone with the answer
     *
     * @throws PaymentProblem own_money, waits_already (409)
     * @throws AuthorizationException the asker does not hold the right of this kind
     */
    public function ask(string $kind, string $subjectId, int $taka, User $by, string $reason, ?string $beneficiaryId = null, ?string $personId = null, ?array $payload = null, #[SensitiveParameter] ?string $account = null): MoneyApproval
    {
        if ($beneficiaryId !== null) {
            $this->assertNotOwn($by, $beneficiaryId, $personId);
        }
        $this->assertHolds($by, $kind, MoneyRights::OF_KIND[$kind] ?? null);

        $now = $this->clock->now();
        try {
            return DB::transaction(function () use ($kind, $subjectId, $taka, $by, $reason, $beneficiaryId, $payload, $account, $now): MoneyApproval {
                MoneyApproval::query()->where('kind', $kind)->where('subject_id', $subjectId)->where('status', 'pending')->where('expires_at', '<=', $now)->update(['status' => 'expired', 'account_enc' => null]);
                $row = MoneyApproval::query()->create([
                    'kind' => $kind, 'subject_id' => $subjectId, 'amount_taka' => $taka, 'beneficiary_user_id' => $beneficiaryId, 'reason' => $reason,
                    'payload' => $payload, 'payload_hash' => Bytea::literal(self::hash($payload)), 'account_enc' => $account, 'requested_by' => $by->id, 'status' => 'pending',
                    'expires_at' => $now->addDays(self::DAYS),
                ]);
                // Words about a payer stand in the row and nowhere else: from there they can go with the account.
                $this->audit->audit('money_approval.asked', $row, after: ['kind' => $kind, 'subject_id' => $subjectId, 'amount_taka' => $taka, 'status' => 'pending'], reason: $beneficiaryId === null ? $reason : null);

                return $row;
            });
        } catch (UniqueConstraintViolationException) {
            throw new PaymentProblem('waits_already');
        }
    }

    /**
     * The second person answers. Inside the transaction that then does what was asked for, under the locks of that thing.
     *
     * @throws PaymentProblem nothing_waits, own_money, second_person_same, asker_may_not (409)
     * @throws AuthorizationException the second person does not hold the right of this kind
     */
    public function decide(string $approvalId, User $by, bool $agrees, ?string $personId = null): MoneyApproval
    {
        $row = MoneyApproval::query()->whereKey($approvalId)->lockForUpdate()->first();
        if ($row === null || $row->status !== 'pending' || $row->expires_at->lessThanOrEqualTo($this->clock->now())) {
            throw new PaymentProblem('nothing_waits');
        }
        if ($row->beneficiary_user_id !== null) {
            $this->assertMayAnswer($row->requested_by, $by, $row->beneficiary_user_id, $personId);
        } elseif ($this->isSamePerson($row->requested_by, $by->id)) {
            throw new PaymentProblem('second_person_same');
        }
        $this->assertHolds($by, $row->kind, MoneyRights::toAgree($row->kind));
        if ($agrees) {
            if ($row->beneficiary_user_id !== null) {
                $this->assertAskerIsNotOwn($row->requested_by, $row->beneficiary_user_id, $personId);
            }
            $this->assertAskerMayStill($row->requested_by, MoneyRights::OF_KIND[$row->kind]);
        }
        $row->forceFill(['status' => $agrees ? 'approved' : 'refused', 'decided_by' => $by->id, 'decided_at' => $this->clock->now(), 'account_enc' => null])->save();
        $this->audit->audit('money_approval.'.$row->status, $row, ['status' => 'pending'], ['status' => $row->status, 'kind' => $row->kind, 'subject_id' => $row->subject_id]);

        return $row;
    }

    /**
     * @param  list<string>  $subjectIds
     * @return array<string, true> which of these wait for an answer
     */
    public function waiting(string $kind, array $subjectIds): array
    {
        return array_fill_keys(MoneyApproval::query()->where('kind', $kind)->where('status', 'pending')->where('expires_at', '>', $this->clock->now())
            ->whereIn('subject_id', $subjectIds)->pluck('subject_id')->all(), true);
    }

    /**
     * @param  list<string>  $subjectIds
     * @return array<string, CarbonImmutable> since when each of these waits for an answer
     */
    public function waitingSince(string $kind, array $subjectIds): array
    {
        return MoneyApproval::query()->where('kind', $kind)->where('status', 'pending')->where('expires_at', '>', $this->clock->now())
            ->whereIn('subject_id', $subjectIds)->get(['subject_id', 'created_at'])
            ->mapWithKeys(static fn (MoneyApproval $row): array => [$row->subject_id => $row->created_at])->all();
    }

    /** Has a second person agreed to this sum, or to a larger one? */
    public function hasAgreed(string $kind, string $subjectId, int $taka): bool
    {
        return MoneyApproval::query()->where('kind', $kind)->where('subject_id', $subjectId)->where('status', 'approved')->where('amount_taka', '>=', $taka)->exists();
    }

    public function isSamePerson(string $one, string $other): bool
    {
        return (bool) DB::scalar('SELECT users_same_person(?::uuid, ?::uuid)', [$one, $other]);
    }

    /** @return list<string> every login of this person, for a question about many rows */
    public function loginIdsOf(string $userId): array
    {
        return array_values(array_map(strval(...), $this->loginsOf($userId)->modelKeys()));
    }

    /** @return Collection<int, User> every login with the phone number of this one, and this one: locked and closed ones too */
    private function loginsOf(string $userId): Collection
    {
        return User::query()->whereKey($userId)
            ->orWhere(static fn ($query) => $query->whereNotNull('phone_hash')->whereRaw('phone_hash = (SELECT me.phone_hash FROM users me WHERE me.id = ?)', [$userId]))
            ->orderBy('id')->get();
    }

    private function assertHolds(User $user, string $kind, ?string $key): void
    {
        if ($key === null || ! MoneyRights::holds($user->id, $key)) {
            throw new AuthorizationException("{$kind} needs the permission ".($key ?? 'of nobody').'.');
        }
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
