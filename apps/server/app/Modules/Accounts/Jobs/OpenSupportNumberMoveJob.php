<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Core\Audit\AuditLogger;
use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Http\PublicUrl;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Models\PhoneChangeEvidence;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\MoveWait;
use App\Modules\Accounts\Support\OpenMoves;
use App\Modules\Accounts\Support\PhoneMoveNotices;
use App\Modules\Accounts\Support\ReturnMark;
use App\Modules\Foundation\Support\SecondStepLock;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * The part of a lost-number request that only a matched account needs (plan-WP-08 decision 37), run after the guest has the
 * answer: the request row, the evidence tied to it, the warning to the owner on the app and on the OLD number, the notice
 * to the staff. It is queued for every submit, matched or not.
 *
 * One open request per account and per new number: the two partial UNIQUEs decide, also between two jobs at once. A second
 * submit is never refused to the guest (review RW8D2, L-1), and here it means one of three things:
 *  - the same account and the same number: a second try. Its photo joins the open request, three at the most, and the tries
 *    are counted;
 *  - the same account and ANOTHER number: a rival claim. The staff hear it once, and an admin must approve (MoveHistory);
 *  - the same number and ANOTHER account: nothing opens; it is written on the open request.
 *
 * A run after a crash or after a text that could not be sent finds its evidence tied to an open request and only warns the
 * owner again, with a new link: a warning twice is better than none, and without one nobody can approve (MoveWait).
 *
 * Rows in the lock order ConfirmPhoneChange owns: the account (1), then the request (3).
 */
final class OpenSupportNumberMoveJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /** Accounts a lost number may be moved for: a lock stays on the account through the move, and so do the days of a switched-off one (`closed`, CR-28). */
    public const array STATUSES = ['active', 'locked', 'closed'];

    /** Photos one request carries: the first and those of two more tries. */
    public const int MAX_PHOTOS = 3;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [5, 30, 60];

    /**
     * @param  string|null  $userId  the account found at submit; null when none was
     * @param  bool  $returns  the way back: the old number typed is the new one proven, and the account was found by its mark
     */
    public function __construct(
        public readonly string $evidenceId,
        public readonly ?string $userId,
        public readonly string $oldPhone,
        public readonly string $newPhone,
        public readonly bool $nameMatched,
        public readonly bool $birthDateMatched,
        public readonly bool $returns = false,
    ) {
        $this->onQueue('default');
    }

    public function handle(SecondStepLock $lock, AuditLogger $audit, PhoneMoveNotices $notices, SettingsService $settings, OpenMoves $open): void
    {
        if ($this->userId === null) {
            return;
        }
        // The owner must be able to object: with no usable public address no request opens (the queue tries again).
        PublicUrl::base();

        try {
            $request = DB::transaction(fn (): ?PhoneChangeRequest => $this->open($this->userId, $lock, $audit, $notices, $settings, $open), 2);
        } catch (UniqueConstraintViolationException $busy) {
            if (! str_contains($busy->getMessage(), 'phone_change_requests_support_new_phone_unique')) {
                throw $busy;
            }
            $this->noteOtherAccount($lock, $audit);

            return;
        }
        if ($request === null) {
            return;
        }
        if ($request->wasRecentlyCreated) {
            $notices->opened($request);
        }
        // Last: a warning that cannot be sent fails this run, and the queue tries again (review RW8D2, M-2).
        $notices->warnOwner($request, $this->returns ? (string) User::query()->findOrFail($request->user_id)->phone_enc : $this->oldPhone);
    }

    /** The open request of this evidence, made now or by an earlier run of this job; null when this submit opens none. */
    private function open(string $userId, SecondStepLock $lock, AuditLogger $audit, PhoneMoveNotices $notices, SettingsService $settings, OpenMoves $open): ?PhoneChangeRequest
    {
        $lock->lockUser($userId);
        $user = User::query()->findOrFail($userId);
        $oldHash = BlindIndex::of(BlindIndex::PHONE, $this->oldPhone);
        // While an account is marked, the way back to that number is the only request it takes: whoever has it now would else
        // hold its one place (review RW8D2, H-1).
        $found = $this->returns ? $user->frozen_phone_hash : ($user->frozen_phone_hash === null ? $user->phone_hash : null);
        if ($user->account_kind !== 'patient' || ! in_array($user->status, self::STATUSES, true) || $user->phone_hash === null || $found === null || ! hash_equals($found, $oldHash)) {
            return null;
        }
        $evidence = PhoneChangeEvidence::query()->find($this->evidenceId);
        if ($evidence === null) {
            return null;
        }
        if ($evidence->request_id !== null) {
            return PhoneChangeRequest::query()->where('id', $evidence->request_id)->whereIn('status', ['pending', 'verified'])->first();
        }

        $newHash = BlindIndex::of(BlindIndex::PHONE, $this->newPhone);
        $waiting = self::waiting()->where('user_id', $userId)->lockForUpdate()->first();
        if ($waiting !== null && $waiting->returns && ! ReturnMark::stands($waiting)) {
            // An admin unlocked the account: that way back can never be approved, and must not hold the one place.
            $open->reject($waiting->newCollection([$waiting]), 'the account was unlocked');
            $waiting = null;
        }
        if ($waiting !== null) {
            hash_equals((string) $waiting->getAttribute('new_phone_hash'), $newHash)
                ? $this->secondTry($waiting, $evidence, $audit)
                : $this->secondClaim($waiting, $audit, $notices);

            return null;
        }

        $request = new PhoneChangeRequest;
        $request->forceFill([
            'user_id' => $userId,
            'old_phone_hash' => $user->phone_hash,
            'new_phone_hash' => $newHash,
            'new_phone_enc' => $this->newPhone,
            'method' => 'support_check',
            'returns' => $this->returns,
            'status' => 'pending',
            'name_matched' => $this->nameMatched,
            'birth_date_matched' => $this->birthDateMatched,
            // As the setting is now: one admin who shortens it later opens no door for a request that waits (RW8D2, L-6).
            'wait_hours' => $settings->int('accounts.phone_move_wait_hours'),
        ])->save();
        $evidence->forceFill(['request_id' => $request->id])->save();
        $audit->audit('phone_move.requested', $request, after: ['status' => 'pending']);

        return $request;
    }

    /** The same number asks for the same account again, with a better photo perhaps: it joins the open request. */
    private function secondTry(PhoneChangeRequest $open, PhoneChangeEvidence $evidence, AuditLogger $audit): void
    {
        // The FIRST two match results stay, or name and birth date could be guessed try by try.
        $open->forceFill(['tries' => $open->tries + 1])->save();
        if (PhoneChangeEvidence::query()->where('request_id', $open->id)->count() >= self::MAX_PHOTOS) {
            return;
        }
        $evidence->forceFill(['request_id' => $open->id])->save();
        $audit->audit('phone_move.evidence_added', $open);
    }

    /** Another number claims the same account: the strongest sign of a theft there is (review RW8D2, M-4). Told once. */
    private function secondClaim(PhoneChangeRequest $open, AuditLogger $audit, PhoneMoveNotices $notices): void
    {
        $first = $open->other_claims === 0;
        $open->forceFill(['other_claims' => $open->other_claims + 1])->save();
        $audit->audit('phone_move.second_claim', $open);
        if ($first) {
            $notices->secondClaim($open);
        }
    }

    /** The new number already waits for ANOTHER account: nothing opens, and the staff of that request see it. */
    private function noteOtherAccount(SecondStepLock $lock, AuditLogger $audit): void
    {
        $busy = fn () => self::waiting()->where('new_phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $this->newPhone)));
        DB::transaction(function () use ($busy, $lock, $audit): void {
            $owner = $busy()->value('user_id');
            if (! is_string($owner)) {
                return;
            }
            $lock->lockUser($owner);
            $open = $busy()->where('user_id', $owner)->lockForUpdate()->first();
            if ($open !== null) {
                $open->forceFill(['other_accounts' => $open->other_accounts + 1])->save();
                $audit->audit('phone_move.other_account', $open);
            }
        }, 2);
    }

    /** @return Builder<PhoneChangeRequest> the requests that still wait for a decision */
    private static function waiting(): Builder
    {
        return PhoneChangeRequest::query()->where('method', 'support_check')->whereIn('status', ['pending', 'verified']);
    }
}
