<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Crypto\BlindIndex;
use App\Core\Http\PublicUrl;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\Sms\SmsSender;
use App\Core\Notify\Sms\SmsUnavailable;
use App\Core\Notify\TemplateRenderer;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\OpenMoves;
use App\Modules\Accounts\Support\PhoneSwitch;
use App\Modules\Foundation\Actions\ConsumeTicket;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\Actions\RecordSecurityEvent;
use App\Modules\Foundation\Actions\SignOutOtherDevices;
use App\Modules\Foundation\Actions\VerifyCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\TicketKind;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Phone move, confirm (FL-38 steps 3 and 4, plan-WP-07 decision 38, R2, R12): both codes on one `phone_change`
 * ticket. The two codes are checked TOGETHER (VerifyCode::handleTogether, B-N10): they are spent only when both are
 * right; a wrong one is counted on its own code and named (`errors.old_code` / `errors.new_code`), and the right one
 * beside it stays good, so a typo never forces a new start. When a code can no longer pass (expired, replaced, out
 * of tries) the move is closed: 422 `phone_change_expired`, start again. Only when BOTH codes are right may the
 * answer say the number already has an account (409 `number_taken`; the move is closed then too).
 *
 * ONE transaction does all of it (verifier round 3 R3-M1, B-R3M1): the check of both codes, their spending, the
 * spent ticket, the phone switched, every other device signed out (their tokens die), the request completed,
 * `phone_changed` written, audit. A wrong try or a closed move is committed first and refused afterwards (R5). After
 * the commit: the notice to the account and the "this was not me" SMS with a single-use freeze link (72 hours) to the
 * OLD number. The link's address is the configured public one (PublicUrl, B-N2), never the host the request named.
 *
 * LOCK ORDER of a phone move. This comment owns it; every path that takes two or more of these rows takes them in
 * this order, and no path waits for row 1 while it holds one of the others:
 *   1. the `users` row of the account (SecondStepLock::lockUser, a no-op UPDATE of a column that is no key: a second
 *      request of the same account waits here, and at REPEATABLE READ it is run again with a fresh view);
 *   2. the `auth_tickets` row(s) of kind `phone_change`;
 *   3. the `phone_change_requests` row(s), in id order (OpenMoves::lock);
 *   4. the `otp_codes` rows, in id order (VerifyCode::handleTogether);
 *   then the account's other `device_sessions` rows (SignOutOtherDevices).
 * Who takes them: decide() here (1, 2, 3, 4, then the device rows) and close() (1, 2, 3); StartPhoneChange::cancel
 * (1, 3); the owner's freeze link, FreezeFromLink with LockAccount::byOwnerLink (1, then 2 by voidAll, then the device
 * rows, then 3; a staff lock takes the same rows but 3); the last step of a sign-in, SignInFlow::nextOrDone (1, its
 * own ticket, then its device row) and its code step, also of a forgotten PIN (1 by lockHolders, 4, then a new ticket);
 * SignOutPatientDevices (1, 2 by voidAll, 4, the device rows). The support move of a lost number (plan-WP-08 decision 37) takes the same order:
 * OpenSupportNumberMoveJob, CheckSupportNumberMove and RefuseSupportNumberMove (1, 3), ObjectToNumberMove (1, its link's
 * ticket, 3), ApproveSupportNumberMove (1, 3, then 2 by voidAll and the device rows; safe because it holds 1).
 * Two paths do NOT take 1: StartPhoneChange::handle takes 3 (it rejects the older pending request) and DeliverCode
 * takes 4 (it voids the live code); after that each only INSERTS rows that reference the account (a request, a ticket,
 * an `auth_events` row). A foreign-key check needs only FOR KEY SHARE on the users row, and lockUser takes FOR NO
 * KEY UPDATE, which lets it through: so neither waits for 1 while it holds 3 or 4.
 * History: before round 3 the finish took 2, 3, 1 and the closing 3, 2 (two confirms of one move, or a confirm and
 * the freeze link, deadlocked; R3-M1). In round 3 lockUser named the key column, which made it a FULL row lock that
 * also stops foreign-key checks: a new start, a code job and the last step of a sign-in on a known device each closed
 * a deadlock with a confirm (verifier round 4, R4-M1 and R4-L5). PhoneMoveRaceTest and PhoneMoveNeighbourRaceTest
 * race every pair named here.
 *
 * The same confirm twice (a double tap, a retry after a lost answer): the second waits at 1 and then finds the ticket
 * spent and the request completed. When it carries the codes the move was finished with it gets the answer of the
 * first (nothing is written again); with anything else it is told the step was already completed (409 `ticket_used`).
 */
final class ConfirmPhoneChange
{
    public function __construct(
        private readonly ConsumeTicket $tickets,
        private readonly VerifyCode $verifyCode,
        private readonly IssueTicket $issue,
        private readonly SignOutOtherDevices $signOutOthers,
        private readonly RecordSecurityEvent $events,
        private readonly SecondStepLock $lock,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
        private readonly PhoneSwitch $phones,
        private readonly OpenMoves $open,
    ) {}

    /** @throws CodeProblem|AuthProblem */
    public function handle(User $user, Surface $surface, string $ticket, string $requestId, string $oldCode, string $newCode, ?string $keepDeviceSessionId): void
    {
        // B-N2: the freeze link is built from the configured public address. If that cannot be used, refuse here,
        // before a code is looked at: nothing is spent and the move works once the address is set.
        PublicUrl::base();

        // Run again once when PostgreSQL ends it for a concurrent change (a waiter at REPEATABLE READ): decide()
        // reads everything it uses inside the transaction, so a second run starts clean.
        $decide = fn (): CodeProblem|AuthProblem|array|null => $this->decide($user->id, $surface, $ticket, $requestId, $oldCode, $newCode, $keepDeviceSessionId);
        try {
            $done = DB::transaction($decide, 2);
        } catch (UniqueConstraintViolationException $taken) {
            // A sign-up wrote the new number after decide() checked it and before the switch (verifier round 4, R4-L4).
            // Everything rolled back, nothing is spent; decided once more, it sees that account and closes the move
            // with 409 number_taken, the answer it gets when the account was there before.
            if (! str_contains($taken->getMessage(), 'users_phone_hash_kind_unique')) {
                throw $taken;
            }
            $done = DB::transaction($decide, 2);
        }

        if ($done instanceof CodeProblem || $done instanceof AuthProblem) {
            // Committed first, refused now: the counted wrong try or the closed move stays (R5, B-N10).
            throw $done;
        }
        if ($done === null) {
            // The second arrival of a confirm that already finished: the same answer, nothing more to do.
            return;
        }

        [$old, $freeze, $locale] = $done;
        $user->refresh();
        DB::afterCommit(static fn () => self::tellOldNumber($old, $freeze, $locale));
    }

    /**
     * This move can never finish (B-N10): its ticket is spent and its request rejected, committed before the refusal
     * is thrown, so no page or app screen stays open on a move that cannot succeed. A new move starts from the form.
     * A move that has finished is left as it is. Rows in the lock order of the class comment.
     */
    public function close(User $user, Surface $surface, string $ticket, string $requestId, string $note): void
    {
        DB::transaction(function () use ($user, $surface, $ticket, $requestId, $note): void {
            $this->lock->lockUser($user->id);
            $this->spend($user->id, $surface, $ticket);
            $request = PhoneChangeRequest::query()->where('id', $requestId)->where('user_id', $user->id)
                ->where('status', 'pending')->lockForUpdate()->first();
            if ($request !== null) {
                $this->reject($request, $note);
            }
        }, 2);
    }

    /**
     * For the web page, whose session lets go of the ticket when the move finishes: is this the second arrival of a
     * confirm of this account's own FINISHED move, with the codes it was finished with? Reads only.
     */
    public function repeatsFinished(User $user, Surface $surface, string $requestId, string $oldCode, string $newCode): bool
    {
        $request = PhoneChangeRequest::query()->where('id', $requestId)->where('user_id', $user->id)->first();

        return $request !== null && $this->finishedWith($request, $surface, $oldCode, $newCode);
    }

    /** Did this account's own move with this id finish? */
    public function isCompleted(User $user, string $requestId): bool
    {
        return PhoneChangeRequest::query()->where('id', $requestId)->where('user_id', $user->id)->where('status', 'completed')->exists();
    }

    /**
     * The whole confirm inside one transaction, rows taken in the lock order of the class comment.
     *
     * @return CodeProblem|AuthProblem|array{0: string, 1: string, 2: string}|null a refusal to throw AFTER the commit
     *                                                                             (something was written); null for the second arrival of a finished confirm; else the old number, the freeze
     *                                                                             link and the account's language of the move just finished
     *
     * @throws CodeProblem|AuthProblem a refusal that wrote nothing (the transaction rolls back): ticket_invalid,
     *                                 ticket_used, account_locked
     */
    private function decide(string $userId, Surface $surface, string $ticket, string $requestId, string $oldCode, string $newCode, ?string $keepDeviceSessionId): CodeProblem|AuthProblem|array|null
    {
        // 1. The account. Read again under its lock: the number may have changed since this request began.
        $this->lock->lockUser($userId);
        $user = User::query()->findOrFail($userId);

        // 2. The ticket: live, or spent (by a twin of this request, a closing, the freeze link).
        $row = $this->tickets->lockForStep($ticket, TicketKind::PhoneChange, $surface, null, $userId);
        $state = $row->getAttribute('state_enc');
        if (! is_array($state) || ($state['request_id'] ?? null) !== $requestId || ! is_string($state['new'] ?? null)) {
            throw CodeProblem::ticketInvalid();
        }
        $new = $state['new'];

        // 3. The request the ticket names, and with it every other open one: a support request is closed when this finishes.
        $rows = $this->open->lock($userId, $requestId);
        $request = $rows->find($requestId) ?? throw CodeProblem::ticketInvalid();

        if ($row->getAttribute('consumed_at') !== null) {
            return $this->finishedWith($request, $surface, $oldCode, $newCode) ? null : throw CodeProblem::ticketUsed();
        }
        if ($request->getAttribute('status') !== 'pending') {
            // Cancelled, or replaced by a newer move: this ticket finishes nothing, and no code is looked at.
            throw CodeProblem::ticketInvalid();
        }
        if ($user->status !== 'active') {
            // A staff lock committed after this request passed sign-in (verifier round 4, R4-L3; the freeze link spends
            // the ticket and rejects the request, so it is answered above): nothing is moved, spent or counted.
            throw new AuthProblem('account_locked', 423);
        }

        // 4. The two codes, together.
        $old = (string) $user->phone_enc;
        $check = $this->verifyCode->handleTogether($surface, [
            'old_code' => ['phone' => $old, 'purpose' => 'phone_change_old', 'code' => $oldCode],
            'new_code' => ['phone' => $new, 'purpose' => 'phone_change_new', 'code' => $newCode],
        ]);
        if ($check->dead !== []) {
            $this->spend($userId, $surface, $ticket);
            $this->reject($request, 'a code expired or ran out of tries');

            return CodeProblem::phoneChangeExpired();
        }
        if (! $check->passed) {
            return CodeProblem::codesInvalid($check->wrong);
        }

        $newHash = BlindIndex::of(BlindIndex::PHONE, $new);
        if (! $this->phones->isFree($newHash, $user->account_kind)) {
            $this->spend($userId, $surface, $ticket);
            $this->reject($request, 'the new number already has an account');

            return new AuthProblem('number_taken', 409);
        }

        $this->tickets->consume($ticket, TicketKind::PhoneChange, $surface, null, $userId);
        $this->phones->to($user, $new);
        $request->forceFill(['status' => 'completed', 'completed_at' => $this->clock->now()])->save();
        $this->open->reject($rows->except([$requestId]), 'the owner moved the number with both codes');
        $this->signOutOthers->handle($user, $keepDeviceSessionId, endInvitations: false);
        $this->events->handle($user, 'phone_changed', 'security.phone_changed');
        $this->audit->audit('phone_change.completed', $request, after: ['status' => 'completed']);

        // R12: the freeze link is a public-website ticket of its own kind (72 h, single use), whatever the surface.
        // B-N2: its address is the configured one (PublicUrl), never the host this request named.
        $freeze = PublicUrl::to('/freeze/'.$this->issue->handle(TicketKind::Freeze, Surface::PatientWeb,
            (string) $request->getAttribute('old_phone_hash'), $user->account_kind, $userId)->ticket);

        return [$old, $freeze, $user->locale];
    }

    /** The request is completed, and these are the two codes it was completed with (nothing is counted or spent). */
    private function finishedWith(PhoneChangeRequest $request, Surface $surface, string $oldCode, string $newCode): bool
    {
        return $request->getAttribute('status') === 'completed' && $this->verifyCode->sameAsSpent($surface, [
            'old_code' => ['phone_hash' => (string) $request->getAttribute('old_phone_hash'), 'purpose' => 'phone_change_old', 'code' => $oldCode],
            'new_code' => ['phone_hash' => (string) $request->getAttribute('new_phone_hash'), 'purpose' => 'phone_change_new', 'code' => $newCode],
        ]);
    }

    /** Spend the move's ticket when it is still good; one that is already expired or spent has nothing left to close. */
    private function spend(string $userId, Surface $surface, string $ticket): void
    {
        try {
            $this->tickets->consume($ticket, TicketKind::PhoneChange, $surface, null, $userId);
        } catch (CodeProblem) {
            // Already expired or spent.
        }
    }

    /** The request, already locked, is rejected with its note and audit row. */
    private function reject(PhoneChangeRequest $request, string $note): void
    {
        $request->forceFill(['status' => 'rejected', 'check_note' => $note])->save();
        $this->audit->audit('phone_change.cancelled', $request, after: ['status' => 'rejected']);
    }

    /** The "this was not me" SMS to the number that was just replaced (no account holds it any more). */
    private static function tellOldNumber(string $old, string $freezeLink, string $locale): void
    {
        $template = NotificationTemplate::query()->publishedFor('security.phone_change_not_me', NotifyChannel::Sms, $locale)->first()
            ?? NotificationTemplate::query()->publishedFor('security.phone_change_not_me', NotifyChannel::Sms, $locale === 'bn' ? 'en' : 'bn')->first();
        $sms = app(SmsSender::class);
        if ($template === null || ! $sms->available()) {
            return;
        }
        try {
            $sms->send($old, app(TemplateRenderer::class)->render((string) $template->body, ['link' => $freezeLink]), 'security.phone_change_not_me');
        } catch (SmsUnavailable) {
            // No gateway: the account owner still has the in-app notice and the device list.
        }
    }
}
