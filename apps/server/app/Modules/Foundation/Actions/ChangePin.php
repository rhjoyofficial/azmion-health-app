<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\PinHasher;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\SecurityNotices;
use Illuminate\Support\Facades\DB;

/**
 * A signed-in person changes the PIN (PUT /{s}/settings/pin, /me/pin): the old PIN (checked under the durable lock,
 * VerifyPin), the new PIN twice. The new PIN is checked first, so a typo there never costs a try of the old one.
 * Writes the hash, `pin_changed_at`, the audit row and the notice `security.pin_changed`.
 */
final class ChangePin
{
    public function __construct(
        private readonly Clock $clock,
        private readonly PinHasher $hasher,
        private readonly VerifyPin $verifyPin,
        private readonly SecondStepLock $lock,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws AuthProblem pin_mismatch, pin_format, pin_too_easy, then VerifyPin's problems for the old PIN */
    public function handle(User $user, string $oldPin, string $newPin, string $newPinAgain): void
    {
        SetPin::assertAcceptable($newPin, $newPinAgain);
        $this->verifyPin->handle($user, $oldPin);

        // Run again once when PostgreSQL ends it (R17): the account is read inside, under the lock, so a second run writes
        // every column again instead of trusting a model the rolled-back first run changed (verifier round 5, R5-L1).
        DB::transaction(function () use ($user, $newPin): void {
            $this->lock->lockUser($user->id);
            $account = User::query()->findOrFail($user->id);
            $now = $this->clock->now();
            $account->forceFill(['pin_hash' => $this->hasher->make($account->id, $newPin), 'pin_changed_at' => $now])->save();
            $this->audit->audit('pin.changed', $account, after: ['pin_hash' => AuditLogger::CHANGED, 'pin_changed_at' => $now]);
            SecurityNotices::sendAfterCommit($account, 'security.pin_changed');
        }, 2);
        $user->refresh();
    }
}
