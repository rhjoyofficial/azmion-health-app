<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Finance;

use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PatientDisplayNames;
use App\Modules\Payments\Actions\Refunds\TellPanel;
use App\Modules\Payments\Actions\Wallet\DecideWalletPayout;
use App\Modules\Payments\Enums\DifferenceKind;
use App\Modules\Payments\Http\Support\MoneyAddress;
use App\Modules\Payments\Http\Support\WaitingRows;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\WalletPayout;
use App\Modules\Payments\Support\MoneyRights;
use App\Modules\Payments\Support\OwnSide;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Wallet money on its way out, for finance (plan-WP-13 decision 29): what needs a hand first, then all of it by cursor. Of an account
 * only the last four digits stand here; the whole number has an address of its own (DecideWalletPayout::account).
 */
final readonly class ListWalletPayouts
{
    private const int AT_ONCE = WaitingRows::AT_ONCE;

    private const array STATES = ['requested', 'approved', 'initiated', 'paid', 'failed', 'refused'];

    public function __construct(private PatientDisplayNames $names, private OwnSide $ownSide, private Clock $clock) {}

    /**
     * @return array<string, mixed> FinanceWalletPayoutsPage
     *
     * @throws InvalidListQuery 422
     */
    public function handle(User $viewer, Request $request): array
    {
        $open = $this->needsAHand();
        $page = ListQuery::from($request)->filters([
            'status' => static fn (Builder $query, string $status) => $query->where('status', in_array($status, self::STATES, true) ? $status : throw InvalidListQuery::filter('status', 'Not a state of a payout.')),
        ])->defaultSort('-id')->cursor(WalletPayout::query());

        return [
            'open' => ['rows' => $this->rows($viewer, $open->take(self::AT_ONCE)), 'hasMore' => $open->count() > self::AT_ONCE],
            'payouts' => ['data' => $this->rows($viewer, new Collection($page->data)), 'meta' => $page->meta],
        ];
    }

    /** @return array{0: Builder<WalletPayout>, 1: Builder<WalletPayout>} the two kinds of needsAHand() */
    public static function waiting(): array
    {
        return [
            WalletPayout::query()->whereNull('payment_id')->whereIn('status', ['requested', 'approved']),
            WalletPayout::query()->where('status', 'initiated')->whereIn('id', self::unclear()->select('wallet_payout_id')),
        ];
    }

    /**
     * To an account and not ended, or to a card and nobody knows how it ends; the oldest first, one more than are shown. Two questions,
     * for each has its index: one question with an "or" would read the whole table.
     *
     * @return Collection<int, WalletPayout>
     */
    private function needsAHand(): Collection
    {
        [$toAccounts, $unclear] = self::waiting();

        return self::oldest($toAccounts)->concat(self::oldest($unclear))
            ->sortBy([['created_at', 'asc'], ['id', 'asc']])->take(self::AT_ONCE + 1)->values();
    }

    /**
     * @param  Builder<WalletPayout>  $query
     * @return Collection<int, WalletPayout>
     */
    private static function oldest(Builder $query): Collection
    {
        return $query->orderBy('created_at')->orderBy('id')->limit(self::AT_ONCE + 1)->get()->toBase();
    }

    /**
     * @param  Collection<int, WalletPayout>  $payouts
     * @return list<array<string, mixed>> of FinanceWalletPayoutRow
     */
    private function rows(User $viewer, Collection $payouts): array
    {
        $ids = $payouts->pluck('id');
        $names = $this->names->namesFor(array_values($payouts->pluck('user_id')->unique()->all()));
        $asked = MoneyApproval::query()->whereIn('kind', [DecideWalletPayout::KIND, TellPanel::KIND])->where('status', 'pending')->where('expires_at', '>', $this->clock->now())
            ->whereIn('subject_id', $ids)->pluck('subject_id');
        $unclear = self::unclear()->whereIn('wallet_payout_id', $ids)->pluck('wallet_payout_id');
        $own = $this->ownSide->of($viewer, $payouts->map(static fn (WalletPayout $one): array => [$one->user_id, null])->all());
        $gate = Gate::forUser($viewer);
        [$mayDecide, $mayPanel, $mayRead] = [$gate->allows(MoneyRights::OF_KIND[DecideWalletPayout::KIND]), $gate->allows(MoneyRights::HAND_REFUND), $gate->allows('payments.ledger.read')];
        $now = $this->clock->now();

        return array_values($payouts->map(static function (WalletPayout $one) use ($names, $asked, $unclear, $own, $mayDecide, $mayPanel, $mayRead, $now): array {
            $isOwn = $own[OwnSide::key($one->user_id, null)];
            $isAsked = $asked->contains($one->id);
            $isByHand = $one->payment_id === null;
            $may = $mayDecide && ! $isOwn && $isByHand;
            $isToPay = $one->status === 'approved' && $one->pay_after !== null && $one->pay_after->lessThanOrEqualTo($now);
            $mayAsk = [
                'pay' => $one->status === 'requested',
                'failed' => $one->status === 'approved',
                'returned' => $one->status === 'paid' && $one->returned_at === null,
            ];

            return [
                'id' => $one->id, 'status' => $one->status, 'taka' => $one->amount_taka, 'payerName' => $names[$one->user_id] ?? null, 'isToCard' => ! $isByHand,
                'accountName' => $one->account_name, 'lastFour' => $one->account_last4,
                'bankNumber' => $one->gateway_refund_no, 'reference' => $one->reference, 'at' => $one->created_at->toIso8601ZuluString(),
                'payAfter' => in_array($one->status, ['requested', 'approved'], true) ? $one->pay_after?->toIso8601ZuluString() : null,
                'endedAt' => ($one->returned_at ?? $one->ended_at)?->toIso8601ZuluString(), 'isReturned' => $one->returned_at !== null,
                'isUnclear' => $unclear->contains($one->id), 'isAsked' => $isAsked, 'whyNot' => $isOwn ? 'own_side' : null,
                'paymentUrl' => $one->payment_id === null || ! $mayRead ? null : MoneyAddress::payment($one->payment_id),
                'askUrl' => $may && ! $isAsked && in_array(true, $mayAsk, true) ? MoneyAddress::payout($one->id, 'ask') : null,
                'asks' => array_search(true, $mayAsk, true) ?: null,
                'refuseUrl' => $may && $one->status === 'requested' ? MoneyAddress::payout($one->id, 'refuse') : null,
                'accountUrl' => $may && $isToPay ? MoneyAddress::payout($one->id, 'account') : null,
                'paidUrl' => $may && $isToPay ? MoneyAddress::payout($one->id, 'paid') : null,
                'panelUrl' => $mayPanel && ! $isOwn && ! $isAsked && $unclear->contains($one->id) ? MoneyAddress::payout($one->id, 'panel') : null,
            ];
        })->all());
    }

    /** @return Builder<MoneyDifference> */
    private static function unclear(): Builder
    {
        return MoneyDifference::query()->whereNotNull('wallet_payout_id')->where('kind', DifferenceKind::RefundUnknown->value)->where('status', 'open');
    }
}
