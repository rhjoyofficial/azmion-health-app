<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\MoveDeciders;
use App\Modules\Accounts\Support\OpenMoves;
use App\Modules\Accounts\Support\ReturnMark;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Support\Facades\DB;

/**
 * An admin locks a patient account they found by a number it LEFT (AD-09; plan-WP-08 decision 37, the way back point 1), for
 * the owner who comes when the 72 hours of the link are over: the lock of LockAccount with the mark that link would have
 * set, so the holder of that number may ask for the account. An account that staff locked before only gets the mark. Admins
 * only, as the unlock: the mark opens a way to a number the account does not have.
 */
final class LockForReturn
{
    public function __construct(
        private readonly LockAccount $lock,
        private readonly ReturnMark $mark,
        private readonly OpenMoves $open,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  string  $moveId  the move by which the account left the number that was searched
     *
     * @throws AuthProblem 404 not_found: no admin, or no such move inside the reuse block of its number
     */
    public function handle(User $admin, string $userId, string $moveId, string $reason): void
    {
        $since = $this->clock->now()->subDays($this->settings->int('accounts.number_reuse_block_days'))->format('Y-m-d H:i:s.uP');
        $move = PhoneChangeRequest::query()->whereKey($moveId)->where('user_id', $userId)->where('status', 'completed')->where('completed_at', '>', $since)->first();
        if ($move === null || ! MoveDeciders::isAdmin($admin->id)) {
            throw new AuthProblem('not_found', 404);
        }

        DB::transaction(function () use ($admin, $userId, $move, $reason): void {
            $this->lock->handle($admin, $userId, $reason);
            $this->mark->set($userId, (string) $move->getAttribute('old_phone_hash'), ReturnMark::BY_ADMIN);
            // As the link does: a move that waits was asked for by whoever has the account now, or replaces the way back.
            $this->open->reject($this->open->lock($userId)->reject(ReturnMark::stands(...)), 'the account was locked for the number it left');
        }, 2);
    }
}
