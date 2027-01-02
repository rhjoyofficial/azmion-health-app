<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Support;

use App\Core\Time\Clock;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Payments\Actions\Approvals\PartnerShare;
use App\Modules\Payments\Actions\Checkout\DecideHeldPayment;
use App\Modules\Payments\Actions\Dues\WaiveDue;
use App\Modules\Payments\Actions\Earnings\LeftShare;
use App\Modules\Payments\Actions\Payouts\ItemFailed;
use App\Modules\Payments\Actions\Payouts\LeftAccount;
use App\Modules\Payments\Actions\Payouts\LiftPayoutHold;
use App\Modules\Payments\Actions\Refunds\TellPanel;
use App\Modules\Payments\Actions\Wallet\AdjustWallet;
use App\Modules\Payments\Actions\Wallet\DecideWalletPayout;
use App\Modules\Payments\Actions\Withdrawals\LastPayout;
use App\Modules\Payments\Contracts\AskedTerms;
use App\Modules\Payments\Contracts\DoctorPayees;
use App\Modules\Payments\Contracts\PartnerShares;
use App\Modules\Payments\Contracts\PayoutAccount;
use App\Modules\Payments\Contracts\PerkTerms;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PayoutItem;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\LeftAccountChecks;
use App\Modules\Payments\Support\MoneyRights;
use App\Modules\Payments\Support\OwnSide;
use App\Modules\Payments\Support\SettingSecondPerson;
use App\Modules\Payments\Support\StaffNames;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Rows;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * Everything that waits for a second person, oldest first (plan-WP-13 decision 44), for the finance pages: refunds that were asked for, and
 * the rows of `money_approvals` that DecideApproval can answer. Whoever cannot answer a row sees it all the same, and why.
 */
final class WaitingRows
{
    /** More rows than this wait behind the first ones. */
    public const int AT_ONCE = 50;

    /** Kinds about money that waits. A change of a setting is shown only to whoever may change settings. */
    private const array MONEY_KINDS = [DecideHeldPayment::KIND, TellPanel::KIND, ItemFailed::KIND, LiftPayoutHold::KIND, LeftShare::KIND, LastPayout::KIND, LeftAccount::KIND, DecideWalletPayout::KIND, AdjustWallet::KIND, WaiveDue::KIND, PerkTerms::COUPON, PerkTerms::STEP, PerkTerms::RULE, PartnerShare::KIND];

    public function __construct(private readonly OwnSide $ownSide, private readonly DoctorPayees $payees, private readonly PartnerShares $partners, private readonly PartnerShare $shares, private readonly TwoPeople $people, private readonly PerkTerms $perks, private readonly Clock $clock) {}

    public function count(User $viewer): int
    {
        return (int) DB::query()->fromSub($this->asked()->toBase(), 'asked')->count() + $this->approvals($viewer)->count();
    }

    /** Since when each of them waits, as rows with `asked_at`. */
    public function moments(User $viewer): Rows
    {
        return DB::query()->fromSub(DB::query()->fromSub($this->asked()->toBase(), 'refunds')->select('asked_at')
            ->unionAll($this->approvals($viewer)->toBase()->select('created_at')), 'waits');
    }

    /** @return array{rows: list<array<string, mixed>>, hasMore: bool} WaitingList */
    public function list(User $viewer): array
    {
        $refunds = $this->asked()->limit(self::AT_ONCE + 1)->toBase()->pluck('first_id')->all();
        $approvals = $this->approvals($viewer)->orderBy('created_at')->orderBy('id')->limit(self::AT_ONCE + 1)->get();
        $rows = $this->rows($viewer, array_map(strval(...), $refunds), $approvals);

        return ['rows' => array_slice($rows, 0, self::AT_ONCE), 'hasMore' => count($rows) > self::AT_ONCE];
    }

    /** @return list<array<string, mixed>> what waits about the basket of this payment */
    public function ofPayment(User $viewer, Payment $payment): array
    {
        $refunds = $this->asked()->where('checkout_id', $payment->checkout_id)->toBase()->pluck('first_id')->all();
        $approvals = $this->approvals($viewer)->where(static fn (Builder $query) => $query
            ->where(static fn (Builder $held) => $held->where('kind', DecideHeldPayment::KIND)->where('subject_id', $payment->id))
            ->orWhere(static fn (Builder $panel) => $panel->where('kind', TellPanel::KIND)->whereIn('subject_id', Refund::query()->select('id')->where('checkout_id', $payment->checkout_id))))
            ->orderBy('created_at')->orderBy('id')->get();

        return $this->rows($viewer, array_map(strval(...), $refunds), $approvals);
    }

    /**
     * One line per request: a refund over two baskets is asked for once and answered once.
     *
     * @return Builder<Refund>
     */
    private function asked(): Builder
    {
        return Refund::query()->where('status', RefundStatus::Requested->value)->groupBy('booking_id', 'reason_code', 'cause_ref')
            ->selectRaw('min(id::text) AS first_id, min(created_at) AS asked_at')->orderByRaw('min(created_at), min(id::text)');
    }

    /** @return Builder<MoneyApproval> */
    private function approvals(User $viewer): Builder
    {
        $kinds = Gate::forUser($viewer)->allows(MoneyRights::OF_KIND[SettingSecondPerson::KIND]) ? [...self::MONEY_KINDS, SettingSecondPerson::KIND] : self::MONEY_KINDS;

        return MoneyApproval::query()->where('status', 'pending')->where('expires_at', '>', $this->clock->now())->whereIn('kind', $kinds);
    }

    /**
     * @param  array<int, string>  $refundIds  the first row of each request
     * @param  Collection<int, MoneyApproval>  $approvals
     * @return list<array<string, mixed>> of WaitingRow, oldest first
     */
    private function rows(User $viewer, array $refundIds, Collection $approvals): array
    {
        $first = Refund::query()->with('checkout')->whereKey($refundIds)->get();
        // All rows of these requests: their sums belong together.
        $sums = Refund::query()->where('status', RefundStatus::Requested->value)->whereIn('cause_ref', $first->pluck('cause_ref'))
            ->groupBy('booking_id', 'reason_code', 'cause_ref')->selectRaw("concat_ws('|', booking_id, reason_code, cause_ref) AS request, sum(amount_taka) AS taka")->toBase()->pluck('taka', 'request');
        $payments = Payment::query()->with('checkout')->whereKey($approvals->where('kind', DecideHeldPayment::KIND)->pluck('subject_id'))->get()->keyBy('id');
        $onTheirWay = Refund::query()->with('checkout')->whereKey($approvals->where('kind', TellPanel::KIND)->pluck('subject_id'))->get()->keyBy('id');

        $persons = PatientDue::query()->whereKey($approvals->where('kind', WaiveDue::KIND)->pluck('subject_id'))->pluck('person_id', 'id');
        /** @var list<array<string, mixed>> $rows */
        $rows = [];
        foreach ($first as $refund) {
            $said = $refund->rule_snapshot;
            $rows[] = ['id' => $refund->id, 'asks' => self::asksRefund($refund->reason_code),
                'amountTaka' => (int) ($sums->get("{$refund->booking_id}|{$refund->reason_code}|{$refund->cause_ref}") ?? throw new LogicException("refund {$refund->id} waits without a sum")), 'setting' => null, 'whose' => null, 'approval' => null, 'isRecovered' => false, 'isOwnPartner' => false,
                'weAlone' => isset($said['we_alone']) ? (bool) $said['we_alone'] : null, 'by' => $refund->requested_by, 'note' => isset($said['note']) ? (string) $said['note'] : null,
                'at' => $refund->created_at, 'endsAt' => null, 'paymentId' => $refund->payment_id, 'side' => self::side($refund->checkout), 'key' => MoneyRights::HAND_REFUND, 'isRefund' => true];
        }
        [$doctors, $recovered] = $this->doctors($viewer, $approvals);
        $partnerIds = array_values($approvals->where('kind', PartnerShare::KIND)->pluck('subject_id')->unique()->all());
        $partners = $partnerIds === [] ? [] : $this->partners->names($partnerIds);
        $ownPartners = $partnerIds === [] ? [] : $this->shares->ownSide($viewer, $partnerIds);
        $given = $this->perks->lines($approvals->whereIn('kind', [PerkTerms::COUPON, PerkTerms::STEP, PerkTerms::RULE])->toBase()->map(static fn (MoneyApproval $row): AskedTerms => $row->asTerms()));
        foreach ($approvals as $row) {
            $about = $payments->get($row->subject_id) ?? $onTheirWay->get($row->subject_id);
            $rows[] = ['id' => $row->id, 'asks' => self::asks($row), 'amountTaka' => in_array($row->kind, [SettingSecondPerson::KIND, LiftPayoutHold::KIND, LeftAccount::KIND, PerkTerms::STEP, PerkTerms::RULE, PartnerShare::KIND], true) ? null : $row->amount_taka, 'setting' => $given[$row->id] ?? self::setting($row), 'whose' => $doctors[$row->id] ?? $partners[$row->subject_id] ?? null, 'approval' => $row->kind === LeftAccount::KIND ? $row : null, 'isRecovered' => isset($recovered[$row->id]), 'isOwnPartner' => $ownPartners[$row->subject_id] ?? false,
                'weAlone' => null, 'by' => $row->requested_by, 'note' => $row->reason, 'at' => $row->created_at, 'endsAt' => $row->expires_at,
                'paymentId' => $about instanceof Refund ? $about->payment_id : $about?->id,
                // A wallet and a due have no basket of their own: the request names who gets the money.
                'side' => self::side($about?->checkout) ?? ($row->beneficiary_user_id === null ? null : [$row->beneficiary_user_id, $persons->get($row->subject_id)]), 'key' => MoneyRights::toAgree($row->kind), 'isRefund' => false];
        }

        return $this->finish($viewer, self::oldestFirst($rows));
    }

    private static function asksRefund(string $reason): string
    {
        return match (true) {
            ! isset(MoneyRights::OF_GIFT[$reason]) => 'refund',
            $reason === 'office_cancel' => 'office_cancel',
            default => 'no_show',
        };
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private static function oldestFirst(array $rows): Collection
    {
        usort($rows, static fn (array $a, array $b): int => [$a['at'], $a['id']] <=> [$b['at'], $b['id']]);

        return new Collection($rows);
    }

    /**
     * Names, addresses, and whether this viewer may answer.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function finish(User $viewer, Collection $rows): array
    {
        $names = StaffNames::of($rows->pluck('by'));
        $mine = User::query()->whereKey($viewer->id)->orWhere(static fn ($query) => $query->whereNotNull('phone_hash')
            ->whereRaw('phone_hash = (SELECT me.phone_hash FROM users me WHERE me.id = ?)', [$viewer->id]))->pluck('id');
        /** @var list<array{0: string, 1: string|null}> $sides */
        $sides = array_values($rows->pluck('side')->filter()->all());
        $own = $this->ownSide->of($viewer, $sides);
        $holds = $rows->pluck('key')->unique()->mapWithKeys(static fn (string $key): array => [$key => Gate::forUser($viewer)->allows($key)]);
        $mayRead = Gate::forUser($viewer)->allows('payments.ledger.read');
        // Whoever may ask or agree. The number of all others is not even decrypted.
        $mayCompare = Gate::forUser($viewer)->any(LeftAccount::KEYS) && Gate::forUser($viewer)->allows(LeftAccount::READS);

        return array_values($rows->map(static function (array $row) use ($names, $mine, $own, $holds, $mayRead, $mayCompare): array {
            $side = $row['side'];
            $whyNot = match (true) {
                ! $holds[$row['key']] => 'no_right',
                $row['isOwnPartner'], $side !== null && $own[OwnSide::key(...$side)] => 'own_side',
                $row['isRecovered'] => 'recovered',
                $mine->contains($row['by']) => 'asked_yourself',
                default => null,
            };
            $isTheirs = $side !== null && $own[OwnSide::key(...$side)];
            $approval = $mayCompare && ! $isTheirs && ! $row['isRecovered'] ? $row['approval'] : null;

            return ['id' => $row['id'], 'asks' => $row['asks'], 'amountTaka' => $row['amountTaka'], 'setting' => $row['setting'], 'whose' => $row['whose'], 'account' => PayoutPages::account(PayoutAccount::read($approval?->account_enc)), 'accountUrl' => $approval === null ? null : MoneyAddress::approval($approval->id, 'account'), 'weAlone' => $row['weAlone'],
                'askedBy' => $names[$row['by']] ?? null, 'note' => $row['note'], 'askedAt' => $row['at']->toIso8601ZuluString(), 'endsAt' => $row['endsAt']?->toIso8601ZuluString(),
                'paymentUrl' => $row['paymentId'] === null || ! $mayRead ? null : MoneyAddress::payment($row['paymentId']),
                'approveUrl' => $whyNot === null ? self::address($row, 'approve') : null, 'refuseUrl' => $whyNot === null ? self::address($row, 'refuse') : null, 'whyNot' => $whyNot];
        })->all());
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  'approve'|'refuse'  $what
     */
    private static function address(array $row, string $what): string
    {
        return $row['isRefund'] ? MoneyAddress::refund($row['id'], $what) : MoneyAddress::approval($row['id'], $what);
    }

    /** @return array{0: string, 1: string}|null who gets the money, and the patient it was for */
    private static function side(?Checkout $basket): ?array
    {
        return $basket === null ? null : [$basket->payer_user_id, $basket->person_id];
    }

    private static function asks(MoneyApproval $row): string
    {
        return match ($row->kind) {
            DecideHeldPayment::KIND => ($row->payload['release'] ?? false) === true ? 'release' : 'refuse',
            TellPanel::KIND => ($row->payload['arrived'] ?? false) === true ? 'arrived' : 'not_arrived',
            ItemFailed::KIND => ($row->payload['what'] ?? null) === ItemFailed::RETURNED ? 'item_returned' : 'item_failed',
            LiftPayoutHold::KIND => 'payout_hold_lift',
            LeftShare::KIND => ($row->payload['to'] ?? null) === LeftShare::TO_DOCTOR ? 'share_to_doctor' : 'share_to_patient',
            LastPayout::KIND => 'last_payout',
            LeftAccount::KIND => 'left_account',
            DecideWalletPayout::KIND => match ($row->payload['what'] ?? null) {
                'failed' => 'payout_failed',
                'returned' => 'payout_returned',
                default => 'payout',
            },
            AdjustWallet::KIND => ($row->payload['direction'] ?? null) === 'down' ? 'wallet_down' : 'wallet_up',
            WaiveDue::KIND => 'waive',
            PartnerShare::KIND => 'partner_share',
            PerkTerms::COUPON => 'coupon',
            PerkTerms::STEP => 'step',
            PerkTerms::RULE => 'earn_rule',
            default => 'setting',
        };
    }

    /**
     * Whose money it is: the second person looks for this name in the statement of the bank. And the new accounts of doctors whose number or
     * second step this viewer changed.
     *
     * @param  Collection<int, MoneyApproval>  $approvals
     * @return array{0: array<string, string>, 1: array<string, true>} by request
     */
    private function doctors(User $viewer, Collection $approvals): array
    {
        $of = static fn (string $kind): Collection => $approvals->where('kind', $kind)->pluck('subject_id', 'id');
        $items = PayoutItem::query()->whereKey($of(ItemFailed::KIND)->values())->pluck('doctor_id', 'id');
        $shares = DoctorEarning::query()->whereKey($of(LeftShare::KIND)->values())->pluck('doctor_id', 'id');
        $doctorIds = $of(LiftPayoutHold::KIND)->union($of(LastPayout::KIND))->union($of(LeftAccount::KIND))->union($of(ItemFailed::KIND)->map(static fn (string $id): mixed => $items->get($id)))
            ->union($of(LeftShare::KIND)->map(static fn (string $id): mixed => $shares->get($id)))->map(strval(...));
        $doctors = $doctorIds->isEmpty() ? [] : $this->payees->of(array_values($doctorIds->unique()->all()));
        $names = [];
        foreach ($doctorIds as $approvalId => $doctorId) {
            $names[$approvalId] = $doctors[$doctorId]->name;
        }
        $accounts = $of(LeftAccount::KIND);
        $logins = $accounts->isEmpty() ? [] : $this->people->loginIdsOf($viewer->id);
        $recovered = [];
        foreach ($accounts as $approvalId => $doctorId) {
            if (LeftAccountChecks::recovered($doctors[$doctorId], $logins)) {
                $recovered[$approvalId] = true;
            }
        }

        return [$names, $recovered];
    }

    /** "Second person from: 5000", or "Our share: 12.5 %" */
    private static function setting(MoneyApproval $row): ?string
    {
        if ($row->kind === PartnerShare::KIND) {
            $share = $row->payload['bp'] ?? null;

            return $share === null ? Words::get('money_office.partner_share.of_all') : Words::get('money_office.partner_share.of', ['percent' => (string) ($share / 100)]);
        }
        if ($row->kind !== SettingSecondPerson::KIND) {
            return null;
        }
        $value = $row->payload['value'] ?? null;

        return Words::get('settings_catalogue.'.($row->payload['key'] ?? '').'.label').': '
            .(is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
