<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Wallet;

use App\Models\User;
use App\Modules\Payments\Actions\Refunds\TellPanel;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\WalletPayout;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\TwoPeople;
use App\Modules\Payments\Support\WalletPayoutLock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * TellPanel for wallet money on its way to a card (plan-WP-13 decision 29): two people say what stands in the panel of the bank. Same kind of
 * request, another subject.
 */
final class TellPayoutPanel
{
    public function __construct(private readonly WalletPayoutLock $lock, private readonly TwoPeople $people, private readonly RecordWalletPayoutAnswer $record) {}

    /**
     * @param  string  $note  what stands in the panel, 10 letters or more
     *
     * @throws PaymentProblem nothing_waits, own_money, waits_already (409)
     * @throws AuthorizationException
     */
    public function ask(User $by, string $payoutId, bool $arrived, string $note): MoneyApproval
    {
        return DB::transaction(function () use ($by, $payoutId, $arrived, $note): MoneyApproval {
            $payout = $this->locked($payoutId);
            $this->people->assertNotOwn($by, $payout->user_id);
            if ($payout->status !== 'initiated' || ! RecordWalletPayoutAnswer::openQuestion($payout->id)->exists()) {
                throw new PaymentProblem('nothing_waits');
            }

            return $this->people->ask(TellPanel::KIND, $payout->id, $payout->amount_taka, $by, $note, $payout->user_id, payload: self::facts($payout, $arrived));
        }, 3);
    }

    /**
     * @throws PaymentProblem nothing_waits, own_money, second_person_same, asker_may_not (409)
     * @throws AuthorizationException
     */
    public function decide(User $by, MoneyApproval $asked, bool $agrees): void
    {
        DB::transaction(function () use ($by, $asked, $agrees): void {
            $payout = $this->locked($asked->subject_id);
            $row = $this->people->decide($asked->id, $by, $agrees);
            if (! $agrees) {
                return;
            }
            $arrived = (bool) ($row->payload['arrived'] ?? throw new PaymentProblem('nothing_waits'));
            if ($payout->status !== 'initiated' || TwoPeople::hash($row->payload) !== TwoPeople::hash(self::facts($payout, $arrived))) {
                throw new PaymentProblem('nothing_waits');
            }
            $arrived ? $this->record->arrived($payout->id, $by, $row->reason) : $this->record->refused($payout->id, $by, $row->reason);
        }, 3);
    }

    private function locked(string $payoutId): WalletPayout
    {
        return $this->lock->take($payoutId)[0] ?? throw new NotFoundHttpException;
    }

    /** @return array{arrived: bool, refund_no: string|null, taka: int} */
    private static function facts(WalletPayout $payout, bool $arrived): array
    {
        return ['arrived' => $arrived, 'refund_no' => $payout->gateway_refund_no, 'taka' => $payout->amount_taka];
    }
}
