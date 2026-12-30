<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Wallet;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\WalletAdjustment;
use App\Modules\Payments\Support\MoneyNotices;
use App\Modules\Payments\Support\MoneyRights;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\TwoPeople;
use App\Modules\Payments\Support\WalletBalance;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Finance puts goodwill into a wallet, or takes out what was put in by mistake (plan-WP-13 decision 30). Never below zero, never for the own
 * side, and above the sum of one person it is only asked for. The reason stands in the row, never in the audit log.
 *
 * Locks: the login (2), the books (15).
 */
final class AdjustWallet
{
    /** `money_approvals.kind` */
    public const string KIND = 'wallet_adjustment';

    public function __construct(
        private readonly TwoPeople $people,
        private readonly WalletBalance $wallet,
        private readonly Postings $postings,
        private readonly MoneyNotices $notices,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  'up'|'down'  $direction
     * @param  string  $reason  10 letters or more
     * @return bool it is done; false: it waits for a second person
     *
     * @throws PaymentProblem own_money, wallet_too_low, waits_already (409)
     * @throws AuthorizationException
     */
    public function handle(User $by, string $userId, string $direction, int $taka, string $reason): bool
    {
        Gate::forUser($by)->authorize(MoneyRights::OF_KIND[self::KIND]);

        return DB::transaction(function () use ($by, $userId, $direction, $taka, $reason): bool {
            $this->hold($userId);
            $this->people->assertNotOwn($by, $userId);
            $this->assertEnough($userId, $direction, $taka);
            if ($this->people->needsSecond($userId, $taka)) {
                $this->people->ask(self::KIND, $userId, $taka, $by, $reason, $userId, payload: self::facts($direction, $taka));

                return false;
            }
            $this->write($userId, $direction, $taka, $reason, $by->id);

            return true;
        }, 3);
    }

    /**
     * The second person.
     *
     * @throws PaymentProblem nothing_waits, own_money, second_person_same, asker_may_not, wallet_too_low (409)
     * @throws AuthorizationException
     */
    public function decide(User $by, MoneyApproval $asked, bool $agrees): void
    {
        DB::transaction(function () use ($by, $asked, $agrees): void {
            $this->hold($asked->subject_id);
            $row = $this->people->decide($asked->id, $by, $agrees);
            if (! $agrees) {
                return;
            }
            $direction = $row->payload['direction'] ?? null;
            if (! in_array($direction, ['up', 'down'], true) || TwoPeople::hash($row->payload) !== TwoPeople::hash(self::facts($direction, $row->amount_taka))) {
                throw new PaymentProblem('nothing_waits');
            }
            $this->assertEnough($row->subject_id, $direction, $row->amount_taka);
            $this->write($row->subject_id, $direction, $row->amount_taka, $row->reason, $row->requested_by, $by->id);
        }, 3);
    }

    /** @param 'up'|'down' $direction */
    private function write(string $userId, string $direction, int $taka, string $reason, string $madeBy, ?string $agreedBy = null): void
    {
        $id = (string) Str::uuid7();
        $entryId = $direction === 'up' ? $this->postings->goodwill($id, $userId, $taka, $madeBy) : $this->postings->walletCorrected($id, $userId, $taka, $madeBy);
        $row = new WalletAdjustment(['user_id' => $userId, 'direction' => $direction, 'amount_taka' => $taka, 'reason' => $reason, 'made_by' => $madeBy, 'agreed_by' => $agreedBy, 'entry_id' => $entryId]);
        $row->forceFill(['id' => $id])->save();
        $this->audit->audit('wallet.adjusted', $row, after: ['user_id' => $userId, 'direction' => $direction, 'amount_taka' => $taka, 'agreed_by' => $agreedBy]);
        DB::afterCommit(fn () => $this->notices->wallet($userId, MoneyNotices::WALLET_CHANGED, $id, 'wallet_adjustment'));
    }

    private function hold(string $userId): void
    {
        if (! User::query()->whereKey($userId)->where('account_kind', 'patient')->where('status', '<>', 'erased')->exists()) {
            throw new NotFoundHttpException;
        }
        $this->people->lockPayers([$userId]);
    }

    /** Read after the login is held. The books refuse less than zero as well. */
    private function assertEnough(string $userId, string $direction, int $taka): void
    {
        if ($direction === 'down' && $this->wallet->free($userId) < $taka) {
            throw new PaymentProblem('wallet_too_low');
        }
    }

    /** @return array{direction: string, taka: int} */
    private static function facts(string $direction, int $taka): array
    {
        return ['direction' => $direction, 'taka' => $taka];
    }
}
