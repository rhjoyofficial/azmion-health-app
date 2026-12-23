<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Moves;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\MoveDecision;
use App\Modules\Accounts\Support\PhoneMoveNotices;
use App\Modules\Accounts\Support\ReturnMark;
use App\Modules\Foundation\Actions\ConsumeTicket;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\TicketKind;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * "This was not me" of a support number move (plan-WP-08 decision 37, R16 b): the owner of the account stops it, from the
 * app where they are signed in or with the link in the SMS to the OLD number. The request is rejected with `objected_at`,
 * and the staff who decide hear it. The account is not locked: the owner still has it.
 *
 * Rows in the lock order ConfirmPhoneChange owns: the account (1), the link's ticket (2), the request (3). The approval
 * takes 1 first too, so an objection and an approval never overlap: whichever comes second finds the other's status.
 *
 * The link is judged by the REQUEST, not by its ticket having been spent: ConsumeTicket::voidAll spends every ticket of an
 * account that staff lock, and an owner must be able to stop a move of an account that was locked too. The link lives as
 * long as a request can wait (14 days, review RW8D2 M-3), and once the request is closed there is nothing left for it to do: after an approval it
 * says that the account has moved, and the freeze link of the later text is the owner's way (ApproveSupportNumberMove).
 */
final class ObjectToNumberMove
{
    /** What the page of the link shows (types/accounts-pages.d.ts, NumberMoveObjectPageProps). */
    public const string CONFIRM = 'confirm';

    public const string DONE = 'done';

    /** A way back: staff know now that both sides say the account is theirs. The request goes on. */
    public const string NOTED = 'noted';

    /** The account has moved already: this link stops nothing any more; the later text to the old number can lock the account. */
    public const string MOVED = 'moved';

    public const string INVALID = 'invalid';

    public function __construct(
        private readonly SecondStepLock $lock,
        private readonly ConsumeTicket $tickets,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
        private readonly PhoneMoveNotices $notices,
    ) {}

    /**
     * The signed-in owner. A move that is already stopped stays as it is and answers the same.
     *
     * @throws AccountsProblem 409 phone_move_closed, when it was already completed
     */
    public function bySignedIn(User $owner, PhoneChangeRequest $request): void
    {
        DB::transaction(function () use ($owner, $request): void {
            $this->lock->lockUser($owner->id);
            $open = $this->locked($owner->id, $request->id);
            if ($open?->status === 'completed') {
                throw new AccountsProblem('phone_move_closed', 409);
            }
            if ($open !== null) {
                $this->reject($open);
            }
        }, 2);
    }

    /** What the link can still do. Reads only: opening a link (or a message app previewing it) changes nothing. */
    public function linkState(string $token): string
    {
        $request = $this->requestOf($token);

        return match (true) {
            $request === null => self::INVALID,
            $request->status === 'completed' => self::MOVED,
            $request->status === 'rejected' => $request->objected_at === null ? self::INVALID : self::DONE,
            $request->objected_at !== null && ReturnMark::stands($request) => self::NOTED,
            default => self::CONFIRM,
        };
    }

    /**
     * Whether the page in $state speaks of a way back, so that it promises only what the press does. While the request is
     * open the mark decides, as in reject(): without it the press stops the request like any other. It tells the holder of
     * the link nothing new: the text that brought the link says the same (accounts.phone_return_requested).
     */
    public function isWayBack(string $token, string $state): bool
    {
        return match ($state) {
            self::NOTED => true,
            self::CONFIRM => ($request = $this->requestOf($token)) !== null && ReturnMark::stands($request),
            self::MOVED => $this->requestOf($token)?->returns === true,
            default => false,
        };
    }

    /** The holder of the link confirmed. @return string the state of the page after it */
    public function byLink(string $token): string
    {
        $link = $this->link($token);
        if ($link === null) {
            return self::INVALID;
        }

        return DB::transaction(function () use ($token, $link): string {
            $this->lock->lockUser($link['user']);
            // Under the lock of the account: a twin of this press waits here, then finds the request stopped.
            $this->tickets->lockForStep($token, TicketKind::MoveObjection, Surface::PatientWeb, userId: $link['user']);
            $open = $this->locked($link['user'], $link['request']);
            if ($open === null) {
                return self::INVALID;
            }
            if ($open->status === 'completed') {
                return self::MOVED;
            }
            if ($open->status === 'rejected') {
                return $open->objected_at === null ? self::INVALID : self::DONE;
            }
            try {
                $this->tickets->consume($token, TicketKind::MoveObjection, Surface::PatientWeb, userId: $link['user']);
            } catch (CodeProblem) {
                // Spent by a staff lock: the open request decides (the class comment).
            }

            return $this->reject($open);
        }, 2);
    }

    /** The request a live link names, read without a lock. */
    private function requestOf(string $token): ?PhoneChangeRequest
    {
        $link = $this->link($token);

        return $link === null ? null : PhoneChangeRequest::query()->where('id', $link['request'])->where('user_id', $link['user'])->first();
    }

    /**
     * The account and request a live link names, or null. The row lock of lockForStep ends with this small transaction, so
     * no path here waits for the account while it holds the ticket.
     *
     * @return array{user: string, request: string}|null
     */
    private function link(string $token): ?array
    {
        try {
            $row = DB::transaction(fn () => $this->tickets->lockForStep($token, TicketKind::MoveObjection, Surface::PatientWeb));
        } catch (CodeProblem) {
            return null;
        }
        $expires = $row->getAttribute('expires_at');
        $state = $row->getAttribute('state_enc');
        $user = $row->getAttribute('user_id');
        if (! $expires instanceof CarbonInterface || ! $expires->greaterThan($this->clock->now()) || ! is_string($user) || ! is_array($state) || ! is_string($state['request_id'] ?? null)) {
            return null;
        }

        return ['user' => $user, 'request' => $state['request_id']];
    }

    private function locked(string $userId, string $requestId): ?PhoneChangeRequest
    {
        return PhoneChangeRequest::query()->where('id', $requestId)->where('user_id', $userId)->where('method', 'support_check')->lockForUpdate()->first();
    }

    /**
     * Stops an open request (locked by the caller); one that is already stopped is left alone. A way back is not stopped: the
     * thief who has the account now gets this link too, and would press it every time (review RW8D2, H-1). The first
     * objection sends it back to be checked again, with both sides heard; a later one changes nothing.
     */
    private function reject(PhoneChangeRequest $request): string
    {
        if (! in_array($request->status, ['pending', 'verified'], true)) {
            return self::DONE;
        }
        if (ReturnMark::stands($request)) {
            if ($request->objected_at === null) {
                $before = $request->status;
                $request->forceFill(['status' => 'pending', 'objected_at' => $this->clock->now(), ...MoveDecision::UNCHECKED])->save();
                $this->audit->audit('phone_move.both_claim', $request, ['status' => $before], ['status' => 'pending']);
                $this->notices->bothClaim($request);
            }

            return self::NOTED;
        }
        $before = $request->status;
        $request->forceFill(['status' => 'rejected', 'objected_at' => $this->clock->now(), 'new_phone_enc' => null])->save();
        $this->audit->audit('phone_move.objected', $request, ['status' => $before], ['status' => 'rejected']);
        $this->notices->objected($request);

        return self::DONE;
    }
}
