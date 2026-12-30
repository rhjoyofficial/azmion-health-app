<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Finance;

use App\Core\Ledger\SharedBalances;
use App\Models\User;
use App\Modules\Payments\Enums\DifferenceKind;
use App\Modules\Payments\Http\Support\MoneyAddress;
use App\Modules\Payments\Http\Support\WaitingRows;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\RefundRequest;
use App\Modules\Payments\Support\HeldMoneyWaits;
use App\Modules\Payments\Support\MoneyRights;
use App\Modules\Payments\Support\NightLine;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\RefundQueue;
use Illuminate\Support\Facades\Gate;

/** The first page of finance: what we owe, and what stands still until somebody does something (plan-WP-13, "Routes" and decision 44). */
final readonly class ShowMoneyHome
{
    public function __construct(private SharedBalances $balances, private WaitingRows $waiting, private RefundQueue $queue, private NightLine $night) {}

    /** @return array<string, mixed> MoneyHomePage */
    public function handle(User $viewer): array
    {
        // A refund that stands still is counted with the refunds.
        $differences = MoneyDifference::query()->where('status', 'open')->where('kind', '<>', DifferenceKind::RefundUnknown->value);
        $oldest = (clone $differences)->orderBy('found_at')->first(['id', 'found_at']);

        return [
            'owedTaka' => $this->balances->of(Postings::OWED_BACK),
            'heldCount' => HeldMoneyWaits::query()->count(),
            'waitingCount' => $this->waiting->count($viewer),
            'stuckCount' => $this->queue->stuck()->count(),
            'requestCount' => RefundRequest::query()->where('status', 'open')->count(),
            'differenceCount' => $differences->count(),
            'differencesSince' => $oldest?->found_at->toIso8601ZuluString(),
            ...$this->night->handle(),
            'waiting' => $this->waiting->list($viewer),
            'urls' => ['payments' => MoneyAddress::PAYMENTS, 'held' => MoneyAddress::HELD, 'papers' => MoneyAddress::PAPERS,
                'differences' => Gate::forUser($viewer)->allows('payments.reconciliation.run') ? MoneyAddress::DIFFERENCES : null,
                'refunds' => Gate::forUser($viewer)->allows(MoneyRights::HAND_REFUND) ? MoneyAddress::REFUNDS : null],
        ];
    }
}
