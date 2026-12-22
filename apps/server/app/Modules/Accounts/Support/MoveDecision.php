<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Database\Casts\Bytea;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Foundation\Support\SecondStepLock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * What the check, the approval and the refusal of a support number move share (plan-WP-08 decision 37): the two rows taken
 * in the lock order ConfirmPhoneChange owns, and the rules about the staff member who decides, asked under those locks.
 * Call it inside a transaction.
 */
final class MoveDecision
{
    /** What a request that goes back to be checked again loses. */
    public const array UNCHECKED = ['checked_by' => null, 'checked_at' => null, 'check_note' => null, 'face_matched' => null, 'old_number_answer' => null];

    public function __construct(
        private readonly SecondStepLock $lock,
        private readonly Clock $clock,
    ) {}

    /**
     * The request under its lock, in one of $statuses, for a staff member who may still decide.
     *
     * @param  list<string>  $statuses
     * @param  bool  $pastItsTime  also a request older than its 14 days, which only a refusal may still take
     *
     * @throws AccountsProblem 409 phone_move_changed: somebody was first, or the owner stopped it; phone_move_expired
     * @throws AuthorizationException the staff account is no longer active, or lost the key, since the page was opened
     * @throws ModelNotFoundException
     */
    public function take(User $staff, string $requestId, array $statuses, bool $pastItsTime = false): PhoneChangeRequest
    {
        $query = PhoneChangeRequest::query()->where('method', 'support_check');
        $this->lock->lockUser((clone $query)->findOrFail($requestId)->user_id);
        $request = $query->lockForUpdate()->findOrFail($requestId);
        if (! MoveDeciders::mayDecide($staff->id)) {
            throw new AuthorizationException('Deciding a number move needs an active account with '.MoveDeciders::KEY.'.');
        }
        if (! in_array($request->status, $statuses, true)) {
            throw new AccountsProblem('phone_move_changed', 409);
        }
        if (! $pastItsTime && ! $this->clock->now()->lessThan(MoveWait::closesAt($request))) {
            throw new AccountsProblem('phone_move_expired', 409);
        }

        return $request;
    }

    /**
     * The account of a request (its row locked by take()), still on the number the request was made for.
     *
     * @throws AccountsProblem 409 phone_move_account_changed
     */
    public function owner(PhoneChangeRequest $request): User
    {
        $owner = User::query()->findOrFail($request->user_id);
        $oldHash = $request->getAttribute('old_phone_hash');
        if (! is_string($owner->phone_hash) || ! is_string($oldHash) || ! hash_equals($oldHash, $owner->phone_hash)) {
            throw new AccountsProblem('phone_move_account_changed', 409);
        }
        // A marked account takes its way back and nothing else; a way back whose mark is gone or changed is over.
        if ($request->returns ? ! ReturnMark::stands($request) : $owner->frozen_phone_hash !== null) {
            throw new AccountsProblem('phone_move_account_changed', 409);
        }

        return $owner;
    }

    /**
     * Who checked the wrong move does not decide about the way back, in neither step: they would judge themselves.
     *
     * @throws AccountsProblem 403 phone_move_first_checker
     */
    public function refuseFirstChecker(User $staff, PhoneChangeRequest $request): void
    {
        if (ReturnMark::undoes($request)?->checked_by === $staff->id) {
            throw new AccountsProblem('phone_move_first_checker', 403);
        }
    }

    /**
     * Nobody decides about their own number, by a check, an approval or a refusal: neither the new one (lead decision O3) nor
     * the old one, which makes it their own patient account (review RW8D2, L-5). Read from the table: the staff member's own
     * number may have changed since they signed in.
     *
     * @throws AccountsProblem 403 phone_move_own_number
     */
    public function refuseOwnNumber(User $staff, PhoneChangeRequest $request): void
    {
        $numbers = array_map(fn (string $column): string => Bytea::literal((string) $request->getAttribute($column)), ['new_phone_hash', 'old_phone_hash']);
        if (User::query()->whereKey($staff->id)->whereIn('phone_hash', $numbers)->exists()) {
            throw new AccountsProblem('phone_move_own_number', 403);
        }
    }
}
