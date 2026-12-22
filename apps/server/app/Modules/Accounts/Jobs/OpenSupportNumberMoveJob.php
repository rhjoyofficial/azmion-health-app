<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Core\Audit\AuditLogger;
use App\Core\Crypto\BlindIndex;
use App\Core\Http\PublicUrl;
use App\Models\User;
use App\Modules\Accounts\Models\PhoneChangeEvidence;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\PhoneMoveNotices;
use App\Modules\Foundation\Support\SecondStepLock;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * The part of a lost-number request that only a matched account needs (plan-WP-08 decision 37), run after the guest has the
 * answer: the request row, the evidence tied to it, the warning to the owner on the app and on the OLD number, the notice
 * to the staff. It is queued for every submit, matched or not.
 *
 * One open request per account and per new number: the two partial UNIQUEs decide, also between two jobs at once. A
 * violation means "already open": nothing more is written and nobody is told again. A run after a crash or after
 * a text that could not be sent finds its evidence tied to an open request and only warns the owner again, with a new link:
 * a warning twice is better than none, and without one nobody can approve the move (MoveWait).
 *
 * Rows in the lock order ConfirmPhoneChange owns: the account (1), then the request (3).
 */
final class OpenSupportNumberMoveJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /** Accounts a lost number may be moved for: a lock stays on the account through the move. */
    public const array STATUSES = ['active', 'locked'];

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [5, 30, 60];

    /** @param  string|null  $userId  the account found by the old number at submit; null when none was */
    public function __construct(
        public readonly string $evidenceId,
        public readonly ?string $userId,
        public readonly string $oldPhone,
        public readonly string $newPhone,
        public readonly bool $nameMatched,
        public readonly bool $birthDateMatched,
    ) {
        $this->onQueue('default');
    }

    public function handle(SecondStepLock $lock, AuditLogger $audit, PhoneMoveNotices $notices): void
    {
        if ($this->userId === null) {
            return;
        }
        // The owner must be able to object: with no usable public address no request opens (the queue tries again).
        PublicUrl::base();

        try {
            $request = DB::transaction(fn (): ?PhoneChangeRequest => $this->open($this->userId, $lock, $audit), 2);
        } catch (UniqueConstraintViolationException $open) {
            if (! str_contains($open->getMessage(), 'phone_change_requests_support_')) {
                throw $open;
            }

            return;
        }
        if ($request === null) {
            return;
        }
        if ($request->wasRecentlyCreated) {
            $notices->opened($request);
        }
        // Last: a warning that cannot be sent fails this run, and the queue tries again (review RW8D2, M-2).
        $notices->warnOwner($request, $this->oldPhone);
    }

    /** The open request of this evidence: made now, or by an earlier run of this job. */
    private function open(string $userId, SecondStepLock $lock, AuditLogger $audit): ?PhoneChangeRequest
    {
        $lock->lockUser($userId);
        $user = User::query()->findOrFail($userId);
        $oldHash = BlindIndex::of(BlindIndex::PHONE, $this->oldPhone);
        if ($user->account_kind !== 'patient' || ! in_array($user->status, self::STATUSES, true) || ! is_string($user->phone_hash) || ! hash_equals($user->phone_hash, $oldHash)) {
            return null;
        }
        $evidence = PhoneChangeEvidence::query()->find($this->evidenceId);
        if ($evidence === null) {
            return null;
        }
        if ($evidence->request_id !== null) {
            return PhoneChangeRequest::query()->where('id', $evidence->request_id)->whereIn('status', ['pending', 'verified'])->first();
        }

        $request = new PhoneChangeRequest;
        $request->forceFill([
            'user_id' => $userId,
            'old_phone_hash' => $oldHash,
            'new_phone_hash' => BlindIndex::of(BlindIndex::PHONE, $this->newPhone),
            'new_phone_enc' => $this->newPhone,
            'method' => 'support_check',
            'status' => 'pending',
            'name_matched' => $this->nameMatched,
            'birth_date_matched' => $this->birthDateMatched,
        ])->save();
        $evidence->forceFill(['request_id' => $request->id])->save();
        $audit->audit('phone_move.requested', $request, after: ['status' => 'pending']);

        return $request;
    }
}
