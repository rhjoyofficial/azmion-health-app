<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Crypto\BlindIndex;
use App\Core\Phone\BdPhone;
use App\Models\User;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\Actions\RequestCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\TicketKind;
use Illuminate\Support\Facades\DB;

/**
 * Phone move, start (FR-ACC-14 path 1, FL-38 steps 1 and 2, plan-WP-07 decision 38): the route has checked step-up.
 * A code goes to the OLD number (`phone_change_old`) and one to the NEW number (`phone_change_new`); a pending
 * `phone_change_requests` row and a `phone_change` ticket (the new number and the request id in its encrypted state)
 * hold the move. Whether the new number already has an account is NOT said here (enumeration needs the SIM): only
 * after the new number's code is right (ConfirmPhoneChange).
 */
final class StartPhoneChange
{
    public function __construct(
        private readonly RequestCode $requestCode,
        private readonly IssueTicket $issue,
        private readonly AuditLogger $audit,
        private readonly SecondStepLock $lock,
    ) {}

    /**
     * @return array{ticket: string, requestId: string, oldMasked: string, newMasked: string}
     *
     * @throws CodeProblem
     */
    public function handle(User $user, Surface $surface, string $newPhone, string $locale): array
    {
        $new = BdPhone::tryParse($newPhone) ?? throw CodeProblem::phoneInvalid();
        $old = (string) $user->phone_enc;
        if ($new === $old) {
            throw CodeProblem::phoneInvalid();
        }

        $this->requestCode->handle($old, 'phone_change_old', $surface, $locale, $user);
        $this->requestCode->handle($new, 'phone_change_new', $surface, $locale, $user);

        return DB::transaction(function () use ($user, $surface, $old, $new): array {
            // One open move per account: an older pending one is rejected, a support move (plan-WP-08 decision 37) too: the
            // owner is signed in and moves the number with both codes. Its new number is cleared, as on every closing.
            PhoneChangeRequest::query()->where('user_id', $user->id)->whereIn('status', ['pending', 'verified'])
                ->update(['status' => 'rejected', 'check_note' => 'replaced by a new request', 'new_phone_enc' => null]);
            $request = new PhoneChangeRequest;
            $request->forceFill([
                'user_id' => $user->id,
                'old_phone_hash' => BlindIndex::of(BlindIndex::PHONE, $old),
                'new_phone_hash' => BlindIndex::of(BlindIndex::PHONE, $new),
                'method' => 'old_and_new_codes',
                'status' => 'pending',
            ])->save();
            $issued = $this->issue->handle(TicketKind::PhoneChange, $surface, BlindIndex::of(BlindIndex::PHONE, $old), $user->account_kind,
                $user->id, state: ['request_id' => (string) $request->getKey(), 'new' => $new]);
            $this->audit->audit('phone_change.started', $request, after: ['method' => 'old_and_new_codes']);

            return ['ticket' => $issued->ticket, 'requestId' => (string) $request->getKey(), 'oldMasked' => BdPhone::mask($old), 'newMasked' => BdPhone::mask($new)];
        });
    }

    /**
     * "Cancel" on the open move: the pending request is rejected; its ticket dies with the session that held it.
     * Rows in the lock order ConfirmPhoneChange owns (the account, then the request), and the request is read under
     * its lock: a cancel that arrives while the confirm is finishing waits, then finds the move completed and leaves
     * it alone (before round 3 it could write "rejected" over a move that had just finished).
     */
    public function cancel(User $user, string $requestId): void
    {
        DB::transaction(function () use ($user, $requestId): void {
            $this->lock->lockUser($user->id);
            $request = PhoneChangeRequest::query()->where('id', $requestId)->where('user_id', $user->id)->where('status', 'pending')
                ->lockForUpdate()->first();
            if ($request === null) {
                return;
            }
            $request->forceFill(['status' => 'rejected', 'check_note' => 'cancelled by the account owner'])->save();
            $this->audit->audit('phone_change.cancelled', $request, after: ['status' => 'rejected']);
        }, 2);
    }
}
