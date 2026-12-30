<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Modules\Payments\Contracts\PassDeals;
use App\Modules\Payments\Contracts\PassMoney;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\StartedPayment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The money of a pass until WP-13b is joined: it writes down who called it and asks PassDeals in the order of the contract. No taka
 * moves here; that is proved by the tests of 13b.
 */
final class PassMoneyStandIn implements PassMoney
{
    /** @var list<string> "settle <id>", "credit <id>", "lapse <id>" */
    public array $calls = [];

    public bool $dueAllowed = true;

    /** The bank called a payment for the difference risky, and it is looked at until then. */
    public ?CarbonImmutable $checkedUntil = null;

    /** The wallet pays all of it at once; otherwise the bank page is open and payArrives() ends it. */
    public bool $walletPaysAll = false;

    public static function bind(): self
    {
        app()->instance(PassMoney::class, $money = new self);

        return $money;
    }

    public function offer(string $interventionId, User $payer): array
    {
        $deal = app(PassDeals::class)->find($interventionId) ?? throw new LogicException('no such pass');

        return [
            'old_taka' => $deal->oldTaka, 'new_taka' => $deal->newTaka, 'difference_taka' => $deal->differenceTaka(),
            'wallet_taka' => $this->walletPaysAll ? $deal->differenceTaka() : 0, 'due_taka' => $this->walletPaysAll ? 0 : $deal->differenceTaka(), 'due_allowed' => $this->dueAllowed, 'why_not' => null,
            'checked_until' => $this->checkedUntil,
        ];
    }

    public function pay(string $interventionId, User $payer, bool $useWallet, int $shownTaka, bool $insteadOfAnother = false): StartedPayment
    {
        if (DB::transactionLevel() > (app()->runningUnitTests() ? 1 : 0)) {
            throw new LogicException('the bank is asked outside of a transaction');
        }
        $this->calls[] = "pay {$interventionId}";
        if (! app(PassDeals::class)->mayDecide($payer, $interventionId)) {
            throw new LogicException('asked before');
        }
        if ($this->checkedUntil !== null) {
            throw new PaymentProblem('being_checked');
        }
        if ($this->walletPaysAll && ! $this->payArrives($interventionId)) {
            throw new PaymentProblem('nothing_to_pay');
        }

        return new StartedPayment('stand-in', $this->walletPaysAll ? null : 'payment', $this->walletPaysAll ? null : 'https://bank.example.test/page');
    }

    /** What the checkout does when the money is there. */
    public function payArrives(string $interventionId): bool
    {
        app()->forgetScopedInstances();

        return DB::transaction(function () use ($interventionId): bool {
            $deals = app(PassDeals::class);
            $deals->lock($interventionId);

            return $deals->accept($interventionId);
        });
    }

    public function settle(string $interventionId, User $payer): void
    {
        if (! $this->dueAllowed) {
            throw new PaymentProblem('due_not_allowed');
        }
        $this->calls[] = "settle {$interventionId}";
    }

    public function credit(string $interventionId): void
    {
        $this->calls[] = "credit {$interventionId}";
    }

    public function lapse(string $interventionId): void
    {
        $this->calls[] = "lapse {$interventionId}";
    }
}
