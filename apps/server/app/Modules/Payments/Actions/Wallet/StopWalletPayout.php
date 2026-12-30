<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Wallet;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\WalletPayout;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The owner of the wallet stops money that is to go to an account ("this was not me", or another account is the right one). Possible until
 * the hours of waiting are over: nobody can have paid it before (DecideWalletPayout::paid), so the money cannot leave twice.
 */
final class StopWalletPayout
{
    public function __construct(private readonly TwoPeople $people, private readonly Postings $postings, private readonly AuditLogger $audit, private readonly Clock $clock) {}

    /** @throws PaymentProblem nothing_waits (409) */
    public function handle(User $payer, string $payoutId): void
    {
        DB::transaction(function () use ($payer, $payoutId): void {
            $this->people->lockPayers([$payer->id]);
            $row = WalletPayout::query()->whereKey($payoutId)->where('user_id', $payer->id)->lockForUpdate()->first() ?? throw new NotFoundHttpException;
            if (! $this->mayStop($row)) {
                throw new PaymentProblem('nothing_waits');
            }
            $before = $row->status;
            // Two people had agreed: the money had left the wallet and comes back.
            $entryId = $before === 'approved' ? $this->postings->walletPayoutFailed($row->id, $payer->id, $row->amount_taka, $payer->id) : null;
            $row->forceFill(['status' => $entryId === null ? 'refused' : 'failed', 'ended_at' => $this->clock->now(), 'end_entry_id' => $entryId])->save();
            MoneyApproval::query()->where('kind', DecideWalletPayout::KIND)->where('subject_id', $row->id)->where('status', 'pending')->update(['status' => 'expired']);
            $this->audit->audit('wallet_payout.stopped', $row, ['status' => $before], ['status' => $row->status, 'amount_taka' => $row->amount_taka]);
        }, 3);
    }

    public function mayStop(WalletPayout $row): bool
    {
        return $row->payment_id === null
            && ($row->status === 'requested' || ($row->status === 'approved' && $row->pay_after !== null && $row->pay_after->greaterThan($this->clock->now())));
    }
}
