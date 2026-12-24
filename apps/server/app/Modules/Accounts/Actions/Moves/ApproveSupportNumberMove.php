<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Moves;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\SentInvitations;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Http\PublicUrl;
use App\Core\Time\Clock;
use App\Core\Time\DateFormat;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Jobs\OpenSupportNumberMoveJob;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\DeletionsSinceMove;
use App\Modules\Accounts\Support\FamiliesSinceMove;
use App\Modules\Accounts\Support\GrantsSinceMove;
use App\Modules\Accounts\Support\MoveDeciders;
use App\Modules\Accounts\Support\MoveDecision;
use App\Modules\Accounts\Support\MoveHistory;
use App\Modules\Accounts\Support\MoveWait;
use App\Modules\Accounts\Support\PhoneMoveNotices;
use App\Modules\Accounts\Support\PhoneSwitch;
use App\Modules\Accounts\Support\ReturnMark;
use App\Modules\Foundation\Actions\ConsumeTicket;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\Actions\RecordSecurityEvent;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\DeviceSessionRevoker;
use App\Modules\Foundation\Support\TicketKind;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The second person approves a checked support number move, and the account moves (plan-WP-08 decision 37). This is the step
 * that hands an account to a SIM, so every rule is asked again here, under the locks of the account and of the request, and
 * none of them trusts what the page showed:
 *
 *  1. the approver: a fresh step-up, active, still holding the key, not the checker, and the new number not their own; an
 *     admin when the owner stopped another request in the last 30 days (MoveHistory, review RW8D2 M-1);
 *  2. the checker: still allowed to decide, asked as of the approver (MoveDeciders). One who was locked, or lost the role or
 *     the key, since the check sends the request BACK to pending (their check no longer counts): that is committed, then
 *     answered 409 `phone_move_check_again`;
 *  3. the request: still `verified` (an objection of the owner closed it), by the same check the approver has read (review
 *     RW8D2, L-7: a page left open would else approve a newer check unread), moved by a conditional UPDATE;
 *  4. the wait (CR-33): the `wait_hours` the request was opened with (L-6) since the owner was warned on the old number, by the server clock,
 *     else 409 `phone_move_too_early` with the time from which it is possible; a move whose owner was never warned is 409
 *     `phone_move_not_warned` (review RW8D2, M-2);
 *  5. the account: still on the number the request was made for, and not erased (one that is switched off keeps its days);
 *  6. the new number: no patient account holds it (409 `phone_move_unavailable`, nothing written, for staff to refuse).
 *
 * Then, in the same transaction: the number is switched (PhoneSwitch, as in the move with both codes), every device session
 * ends with its app tokens, every open ticket of the account is spent, the invitations it has sent end, `phone_changed` is recorded. The old number is held
 * back from new sign-ups by WP-07's reuse block, which reads the completed request. A lock on the account stays. The person
 * must choose a new PIN, so the cool-off after a PIN reset starts for every move (review RW8D2, M-5).
 *
 * The owner's way back: the old number gets WP-07's freeze link (R12: 72 hours, once; FreezeFromLink), because two staff may
 * approve before the owner reads the first warning. If no such link can be made (PublicUrl) or no text sent, nothing moves.
 */
final class ApproveSupportNumberMove
{
    public const string CHECKER_GONE = 'the checker is no longer active';

    public const string CHECKER_WITHOUT_KEY = 'the checker may no longer decide a number move';

    public function __construct(
        private readonly MoveDecision $decision,
        private readonly MoveHistory $history,
        private readonly StepUpGate $stepUp,
        private readonly PhoneSwitch $phones,
        private readonly DeviceSessionRevoker $devices,
        private readonly ConsumeTicket $tickets,
        private readonly SentInvitations $invitations,
        private readonly GrantsSinceMove $since,
        private readonly FamiliesSinceMove $families,
        private readonly DeletionsSinceMove $deletions,
        private readonly IssueTicket $issue,
        private readonly RecordSecurityEvent $events,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
        private readonly PhoneMoveNotices $notices,
    ) {}

    /**
     * @param  CarbonImmutable  $checkedAt  the time of the check the approver has read (phone_change_requests.checked_at)
     * @return 'moved'|'returned'|'returned_off'|'returned_undone' the last three for a way back: the account is open; it stays
     *                                                             switched off (CR-28); the accept of its deletion was taken back
     *
     * @throws AccountsProblem|AuthProblem|AuthorizationException
     */
    public function handle(User $approver, string $requestId, string $reason, CarbonImmutable $checkedAt): string
    {
        if (! $this->stepUp->isFresh()) {
            throw AuthProblem::stepUpRequired();
        }
        PublicUrl::base();
        if (! $this->notices->canText()) {
            throw new AccountsProblem('phone_move_text_not_sent', 503);
        }

        try {
            $done = DB::transaction(fn (): ?string => $this->decide($approver, $requestId, $reason, $checkedAt), 2);
        } catch (UniqueConstraintViolationException $taken) {
            // A sign-up took the new number between the check and the switch: everything rolled back.
            if (! str_contains($taken->getMessage(), 'users_phone_hash_kind_unique')) {
                throw $taken;
            }
            throw new AccountsProblem('phone_move_unavailable', 409);
        } catch (QueryException $refused) {
            // Whoever came in since the move cannot be taken out: the only adult who would stay is switched off, and the owner is
            // no longer in that family. Everything rolled back.
            throw str_contains($refused->getMessage(), '(last-adult rule)') ? new AccountsProblem(FamiliesSinceMove::HEIR_OFF, 409) : $refused;
        }

        return $done ?? throw new AccountsProblem('phone_move_check_again', 409);
    }

    /**
     * Null when the request went back to be checked again; else what handle() answers.
     *
     * @return 'moved'|'returned'|'returned_off'|'returned_undone'|null
     */
    private function decide(User $approver, string $requestId, string $reason, CarbonImmutable $checkedAt): ?string
    {
        // The families before the account, the order of every family Action (FamiliesSinceMove): a way back changes them too.
        $undone = ReturnMark::undoes(PhoneChangeRequest::query()->findOrFail($requestId));
        if ($undone?->completed_at !== null) {
            $this->families->lock($undone->user_id, $undone->completed_at);
        }
        $request = $this->decision->take($approver, $requestId, ['verified']);
        if ($request->checked_at?->equalTo($checkedAt) !== true) {
            throw new AccountsProblem('phone_move_changed', 409);
        }
        if ($request->checked_by === $approver->id) {
            throw new AccountsProblem('phone_move_same_person', 403);
        }
        $this->decision->refuseOwnNumber($approver, $request);
        $this->decision->refuseFirstChecker($approver, $request);
        if ($request->returns && ! MoveDeciders::mayReturn($approver->id)) {
            throw new AccountsProblem('phone_move_needs_unlock', 403);
        }
        if ($this->history->needsAdmin($request) && ! MoveDeciders::mayDecideAsAdmin($approver->id)) {
            throw new AccountsProblem('phone_move_needs_admin', 403);
        }

        if ($request->checked_by === null || ! MoveDeciders::mayDecide($request->checked_by)) {
            $active = User::query()->whereKey($request->checked_by)->where('status', 'active')->exists();
            $request->forceFill(['status' => 'pending', ...MoveDecision::UNCHECKED])->save();
            $this->audit->audit('phone_move.sent_back', $request, ['status' => 'verified'], ['status' => 'pending'], $active ? self::CHECKER_WITHOUT_KEY : self::CHECKER_GONE);

            return null;
        }

        $from = MoveWait::until($request) ?? throw new AccountsProblem('phone_move_not_warned', 409);
        if ($this->clock->now()->lessThan($from)) {
            throw new AccountsProblem('phone_move_too_early', 409, values: ['time' => DateFormat::dateTime($from), 'approvable_at' => DhakaTime::toDhaka($from)->toIso8601String()]);
        }

        $user = $this->decision->owner($request);
        $new = $request->new_phone_enc;
        $oldHash = (string) $user->phone_hash;
        if ($new === null || ! in_array($user->status, OpenSupportNumberMoveJob::STATUSES, true)) {
            throw new AccountsProblem('phone_move_account_changed', 409);
        }
        if (! $this->phones->isFree((string) $request->getAttribute('new_phone_hash'), $user->account_kind)) {
            throw new AccountsProblem('phone_move_unavailable', 409);
        }

        $old = (string) $user->phone_enc;
        // The time of the wrong move, for a way back alone.
        $since = $request->returns ? (ReturnMark::undoes($request)->completed_at ?? throw new LogicException("The way back {$request->id} undoes no completed move.")) : null;
        $this->complete($request, $approver);
        // A new PIN before anything else (review RW8D2, M-5): somebody who has seen the old one could go straight in, and the
        // cool-off of decision 46 runs only after a reset.
        // A way back lifts the lock and its mark in the same UPDATE: the table lets no mark stand on an open account. The account is
        // open again, or closed as it was when its owner asked for the deletion before the wrong move (CR-28, DeletionsSinceMove).
        $user->forceFill(['pin_reset_required' => true] + ($since === null ? [] : ['frozen_phone_hash' => null] + $this->deletions->loginAfter($user, $since)));
        $this->phones->to($user, $new);
        // Nothing won before the move acts after it: the tickets first, then the devices, as a staff lock does it.
        $this->tickets->voidAll($user->id, freezeToo: $request->returns);
        $this->invitations->endAll($user->id, SentInvitations::PHONE_MOVED);
        $this->devices->revokeAll($user->id, null, $approver->id);
        $this->events->handle($user, 'phone_changed');
        $this->audit->audit('phone_move.completed', $request, ['status' => 'verified'], ['status' => 'completed', 'approved_by' => $approver->id], $reason);
        if ($since !== null) {
            $this->events->handle($user, 'number_returned');
            $this->audit->audit('account.unlocked', $user, ['status' => 'locked'], ['status' => $user->status, 'pin_reset_required' => true], $reason);
            $deletions = $this->deletions->cancel($user, $since);
            $this->since->end($approver, $user, $since);
            $this->families->end($approver, $user, $since, $request->refresh()->completed_at ?? throw new LogicException("The way back {$request->id} is not completed."));
            ($deletions['tell'])();
            // No link for the number given up: whoever holds it could lock the owner out with it once more.
            $this->notices->returnedAfterCommit($request, $user, $old, $new);

            return match (true) {
                $deletions['acceptUndone'] => 'returned_undone',
                $user->status === 'closed' => 'returned_off',
                default => 'returned',
            };
        }
        // Made after the tickets are spent, and bound to the number that was replaced, as in ConfirmPhoneChange.
        $freeze = $this->issue->handle(TicketKind::Freeze, Surface::PatientWeb, $oldHash, $user->account_kind, $user->id)->ticket;
        $this->notices->completedAfterCommit($request, $user, $old, $new, PublicUrl::to('/freeze/'.$freeze));

        return 'moved';
    }

    /** One conditional UPDATE: a request that is no longer `verified` completes nothing, whatever was read before. */
    private function complete(PhoneChangeRequest $request, User $approver): void
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
        $done = PhoneChangeRequest::query()->whereKey($request->id)->where('status', 'verified')->update([
            'status' => 'completed', 'approved_by' => $approver->id, 'approved_at' => $now, 'completed_at' => $now, 'new_phone_enc' => null,
        ]);
        if ($done !== 1) {
            throw new AccountsProblem('phone_move_changed', 409);
        }
    }
}
