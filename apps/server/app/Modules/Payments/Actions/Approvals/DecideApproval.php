<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Approvals;

use App\Models\User;
use App\Modules\Payments\Actions\Checkout\DecideHeldPayment;
use App\Modules\Payments\Actions\Dues\WaiveDue;
use App\Modules\Payments\Actions\Earnings\LeftShare;
use App\Modules\Payments\Actions\Payouts\ItemFailed;
use App\Modules\Payments\Actions\Payouts\LeftAccount;
use App\Modules\Payments\Actions\Payouts\LiftPayoutHold;
use App\Modules\Payments\Actions\Refunds\TellPanel;
use App\Modules\Payments\Actions\Wallet\AdjustWallet;
use App\Modules\Payments\Actions\Wallet\DecideWalletPayout;
use App\Modules\Payments\Actions\Wallet\TellPayoutPanel;
use App\Modules\Payments\Actions\Withdrawals\LastPayout;
use App\Modules\Payments\Contracts\PerkTerms;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\WalletPayout;
use App\Modules\Payments\Support\MoneyRights;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\SettingSecondPerson;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The second person answers one row of `money_approvals`: here is only decided which Action knows this kind. A later piece adds its own line. */
final readonly class DecideApproval
{
    public function __construct(
        private DecideHeldPayment $held,
        private TellPanel $panel,
        private DecideSettingValue $setting,
        private ItemFailed $item,
        private LiftPayoutHold $hold,
        private LeftShare $share,
        private LastPayout $last,
        private LeftAccount $account,
        private TellPayoutPanel $payoutPanel,
        private DecideWalletPayout $payout,
        private AdjustWallet $adjust,
        private WaiveDue $waive,
        private PartnerShare $partnerShare,
        private PerkTerms $perks,
    ) {}

    /**
     * @throws PaymentProblem nothing_waits, own_money, second_person_same, asker_may_not, item_moved, hold_own_recovery, share_held (409)
     * @throws AuthorizationException
     * @throws NotFoundHttpException no such row, or one of a kind that this login has no right for: both look the same
     */
    public function handle(User $by, string $approvalId, bool $agrees): void
    {
        $row = MoneyApproval::query()->find($approvalId);
        $key = MoneyRights::toAgree($row->kind ?? '');
        if ($row === null || $key === null || ! Gate::forUser($by)->allows($key)) {
            throw new NotFoundHttpException;
        }
        match ($row->kind) {
            DecideHeldPayment::KIND => $this->held->decide($by, $row, $agrees),
            // One kind, two things that the bank carries: a refund, or wallet money.
            TellPanel::KIND => WalletPayout::query()->whereKey($row->subject_id)->exists() ? $this->payoutPanel->decide($by, $row, $agrees) : $this->panel->decide($by, $row, $agrees),
            DecideWalletPayout::KIND => $this->payout->decide($by, $row, $agrees),
            AdjustWallet::KIND => $this->adjust->decide($by, $row, $agrees),
            WaiveDue::KIND => $this->waive->decide($by, $row, $agrees),
            SettingSecondPerson::KIND => $this->setting->handle($by, $row->id, $agrees),
            ItemFailed::KIND => $this->item->decide($by, $row, $agrees),
            LiftPayoutHold::KIND => $this->hold->decide($by, $row, $agrees),
            LeftShare::KIND => $this->share->decide($by, $row, $agrees),
            LastPayout::KIND => $this->last->decide($by, $row, $agrees),
            LeftAccount::KIND => $this->account->decide($by, $row, $agrees),
            PartnerShare::KIND => $this->partnerShare->decide($by, $row, $agrees),
            PerkTerms::COUPON, PerkTerms::STEP, PerkTerms::RULE => $this->perks->decide($by, $row->asTerms(), $agrees),
            default => throw new NotFoundHttpException,
        };
    }
}
