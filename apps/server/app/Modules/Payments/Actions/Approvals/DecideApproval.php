<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Approvals;

use App\Models\User;
use App\Modules\Payments\Actions\Checkout\DecideHeldPayment;
use App\Modules\Payments\Actions\Earnings\LeftShare;
use App\Modules\Payments\Actions\Payouts\ItemFailed;
use App\Modules\Payments\Actions\Payouts\LiftPayoutHold;
use App\Modules\Payments\Actions\Refunds\TellPanel;
use App\Modules\Payments\Actions\Withdrawals\LastPayout;
use App\Modules\Payments\Models\MoneyApproval;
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
            TellPanel::KIND => $this->panel->decide($by, $row, $agrees),
            SettingSecondPerson::KIND => $this->setting->handle($by, $row->id, $agrees),
            ItemFailed::KIND => $this->item->decide($by, $row, $agrees),
            LiftPayoutHold::KIND => $this->hold->decide($by, $row, $agrees),
            LeftShare::KIND => $this->share->decide($by, $row, $agrees),
            LastPayout::KIND => $this->last->decide($by, $row, $agrees),
            default => throw new NotFoundHttpException,
        };
    }
}
