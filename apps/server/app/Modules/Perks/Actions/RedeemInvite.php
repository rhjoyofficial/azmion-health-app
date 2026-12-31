<?php

declare(strict_types=1);

namespace App\Modules\Perks\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\InviteDoor;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Payments\Contracts\BasketSums;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Perks\Models\InviteCode;
use App\Modules\Perks\Models\InviteRedemption;
use App\Modules\Perks\Support\CodeTries;
use App\Modules\Perks\Support\CouponDesk;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Somebody says who invited them (plan-WP-14 decision 7): at the sign-up, or in the app until their first basket. The inviter hears nothing
 * now, and later only that a reward came.
 */
final readonly class RedeemInvite implements InviteDoor
{
    public function __construct(private CodeTries $tries, private SettingsService $settings, private AuditLogger $audit, private ConcurrencyErrorDetector $errors) {}

    public function isOpen(): bool
    {
        return $this->settings->bool('invite.enabled');
    }

    public function take(User $user, ?string $code, ?string $deviceHash): void
    {
        if (CouponDesk::clean($code) === null || ! $this->isOpen()) {
            return;
        }
        try {
            // A savepoint: what fails here is undone alone.
            DB::transaction(fn () => $this->handle($user, (string) $code, $deviceHash));
        } catch (PaymentProblem) {
            // The page said before that an unknown code does not stop the sign-up.
        } catch (Throwable $e) {
            if ($this->errors->causedByConcurrencyError($e)) {
                throw $e;
            }
            report($e);
        }
    }

    /** @throws PaymentProblem invites_paused, invite_late, invite_taken (409), invite_wrong (422), too_many_codes (429) */
    public function handle(User $user, string $code, ?string $deviceHash): void
    {
        if (! $this->isOpen()) {
            throw new PaymentProblem('invites_paused', 409, 'invite_code');
        }
        if (InviteRedemption::query()->where('invitee_user_id', $user->id)->exists()) {
            throw new PaymentProblem('invite_taken', 409, 'invite_code');
        }
        if (BasketSums::hasAny($user->id)) {
            throw new PaymentProblem('invite_late', 409, 'invite_code');
        }
        $clean = CouponDesk::clean($code);
        $found = $this->tries->look($user->id, static fn (): ?InviteCode => $clean === null ? null : InviteCode::query()->where('code', $clean)
            ->whereHas('owner', static fn ($owner) => $owner->where('status', 'active'))->first());
        // One answer for a code that nobody has, the own one, and that of a friend whom this person invited: no answer tells who somebody is.
        if ($found === null || $found->user_id === $user->id || $this->wasInvitedBy((string) $found->user_id, $user->id)) {
            throw new PaymentProblem('invite_wrong', 422, 'invite_code');
        }
        try {
            DB::transaction(function () use ($user, $found, $deviceHash): void {
                $invite = InviteRedemption::query()->create(['invite_code_id' => $found->id, 'invitee_user_id' => $user->id, 'device_fingerprint_hash' => $deviceHash]);
                $this->audit->audit('invite.taken', $invite, after: ['invite_code_id' => $found->id]);
            });
        } catch (UniqueConstraintViolationException) {
            throw new PaymentProblem('invite_taken', 409, 'invite_code');
        } catch (QueryException $e) {
            // The other person took the code of this one in the same moment; the database lets one of them.
            throw $e->getCode() === '23514' ? new PaymentProblem('invite_wrong', 422, 'invite_code') : $e;
        }
    }

    private function wasInvitedBy(string $userId, string $inviterId): bool
    {
        return InviteRedemption::query()->where('invitee_user_id', $userId)->whereHas('inviteCode', static fn ($code) => $code->where('user_id', $inviterId))->exists();
    }
}
