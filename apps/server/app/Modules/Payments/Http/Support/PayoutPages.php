<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Support;

use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Payments\Actions\Payouts\ItemFailed;
use App\Modules\Payments\Actions\Payouts\ReadItemAccount;
use App\Modules\Payments\Contracts\DoctorPayee;
use App\Modules\Payments\Contracts\DoctorPayees;
use App\Modules\Payments\Contracts\PayoutAccount;
use App\Modules\Payments\Models\PayoutHold;
use App\Modules\Payments\Models\PayoutItem;
use App\Modules\Payments\Models\PayoutRun;
use App\Modules\Payments\Models\WithdrawalRequest;
use App\Modules\Payments\Support\DoctorBalance;
use App\Modules\Payments\Support\DoctorSignal;
use App\Modules\Payments\Support\LeftAccountChecks;
use App\Modules\Payments\Support\OwnSide;
use App\Modules\Payments\Support\PayoutChecks;
use App\Modules\Payments\Support\PayoutsUnderWay;
use App\Modules\Payments\Support\StaffNames;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The rows of the finance pages about payouts (plan-WP-13 decisions 38 to 40). They say why something cannot be done instead of hiding it. The
 * whole number of an account stands in none of them: ReadItemAccount gives it, one at a time.
 */
final readonly class PayoutPages
{
    private const int LEFT = 50;

    public function __construct(
        private DoctorPayees $doctors,
        private DoctorBalance $balance,
        private PayoutChecks $checks,
        private TwoPeople $people,
        private OwnSide $ownSide,
        private SettingsService $settings,
        private LeftAccountChecks $accounts,
        private DoctorSignal $signal,
    ) {}

    /**
     * @param  iterable<WithdrawalRequest>  $requests
     * @return list<array<string, mixed>> OfficeWithdrawalRow
     */
    public function requests(User $viewer, iterable $requests): array
    {
        $requests = new Collection($requests);
        $ids = array_values(array_map(strval(...), $requests->pluck('doctor_id')->unique()->all()));
        $doctors = $this->doctors->of($ids);
        $ready = $this->balance->readyOf($ids);
        $stopped = PayoutHold::query()->whereIn('doctor_id', $ids)->whereNull('lifted_at')->pluck('doctor_id')->flip();
        $own = $this->own($viewer, $doctors);
        $mayStop = Gate::forUser($viewer)->allows('payments.payout_holds.lift');
        $mayDecide = Gate::forUser($viewer)->allows('payments.withdrawals.decide');
        $waitHours = $this->checks->waitHours();
        $signals = $this->signal->of($ids);

        return array_values($requests->map(function (WithdrawalRequest $request) use ($doctors, $ready, $stopped, $waitHours, $own, $mayStop, $mayDecide, $signals): array {
            $doctor = $doctors[$request->doctor_id];
            $isOwn = $own[$doctor->userId];
            $isStopped = $stopped->has($doctor->doctorId);

            return ['id' => $request->id, 'doctorName' => $doctor->name, 'amountTaka' => $request->amount_taka, 'askedAt' => $request->created_at->toIso8601ZuluString(),
                'readyTaka' => $ready[$doctor->doctorId] ?? 0, 'account' => self::account($doctor->account),
                'problem' => $this->checks->problem($doctor, $ready[$doctor->doctorId] ?? 0, $isStopped, $waitHours),
                'isOwnSide' => $isOwn, 'signal' => $signals[$doctor->doctorId] ?? null,
                'decideUrl' => $isOwn || ! $mayDecide ? null : MoneyAddress::decideWithdrawal($request->id),
                'stopUrl' => $isOwn || $isStopped || ! $mayStop ? null : MoneyAddress::payoutHold($doctor->doctorId)];
        })->all());
    }

    /**
     * @param  iterable<PayoutHold>  $holds
     * @param  list<string>  $asked  the doctors for whom somebody has asked to let the payouts go on
     * @return list<array<string, mixed>> PayoutHoldRow
     */
    public function holds(User $viewer, iterable $holds, array $asked): array
    {
        $holds = new Collection($holds);
        $doctors = $this->doctors->of(array_values(array_map(strval(...), $holds->pluck('doctor_id')->all())));
        $own = $this->own($viewer, $doctors);
        $names = StaffNames::of($holds->pluck('opened_by'));
        $mayLift = Gate::forUser($viewer)->allows('payments.payout_holds.lift');

        return array_values($holds->map(static function (PayoutHold $hold) use ($doctors, $own, $names, $asked, $mayLift): array {
            $doctor = $doctors[$hold->doctor_id];
            $isAsked = in_array($hold->doctor_id, $asked, true);

            return ['id' => $hold->id, 'doctorName' => $doctor->name, 'reason' => $hold->reason, 'since' => $hold->opened_at->toIso8601ZuluString(),
                'openedBy' => $names[$hold->opened_by] ?? null, 'isAsked' => $isAsked,
                'liftUrl' => $isAsked || ! $mayLift || $own[$doctor->userId] ? null : MoneyAddress::payoutHold($hold->doctor_id).'/lift'];
        })->all());
    }

    /**
     * Doctors who have left and are still owed something, those with the most first.
     *
     * @param  list<string>  $asked  the doctors for whom somebody has asked for the last payout
     * @param  list<string>  $accountAsked  and those for whom somebody has typed another account
     * @return array{rows: list<array<string, mixed>>, hasMore: bool} LeftDoctorRow
     */
    public function left(User $viewer, array $asked, array $accountAsked): array
    {
        $ids = $this->doctors->left();
        $ready = $this->balance->readyOf($ids);
        $waiting = $this->balance->waitingOf($ids);
        $owed = array_filter($ids, static fn (string $id): bool => ($ready[$id] ?? 0) > 0 || ($waiting[$id] ?? 0) > 0);
        usort($owed, static fn (string $a, string $b): int => [$ready[$b] ?? 0, $a] <=> [$ready[$a] ?? 0, $b]);
        $some = array_slice($owed, 0, self::LEFT);
        $doctors = $this->doctors->of($some);
        $own = $this->own($viewer, $doctors);
        $open = WithdrawalRequest::query()->whereIn('doctor_id', $some)->whereIn('status', PayoutsUnderWay::OPEN)->pluck('doctor_id')->flip();
        $stopped = PayoutHold::query()->whereIn('doctor_id', $some)->whereNull('lifted_at')->pluck('doctor_id')->flip();
        $unspoken = PayoutHold::query()->whereIn('doctor_id', $some)->where('reason', PayoutHold::RECOVERY)->whereNull('lifted_at')->pluck('doctor_id')->flip();
        $logins = $this->people->loginIdsOf($viewer->id);
        $minimum = $this->settings->int('payouts.min_withdrawal_taka');
        $waitHours = $this->checks->waitHours();
        $mayAsk = Gate::forUser($viewer)->allows('payments.withdrawals.decide');

        return ['rows' => array_map(function (string $id) use ($doctors, $ready, $waiting, $own, $open, $waitHours, $stopped, $asked, $accountAsked, $minimum, $mayAsk, $unspoken, $logins): array {
            $doctor = $doctors[$id];
            $taka = $ready[$id] ?? 0;
            $problem = match (true) {
                $open->has($id) => 'last_payout_open',
                $taka < $minimum && $taka >= 0 => 'last_payout_too_small',
                default => $this->checks->problem($doctor, $taka, $stopped->has($id), $waitHours),
            };
            $isAsked = in_array($id, $asked, true);
            $isAccountAsked = in_array($id, $accountAsked, true);
            $accountProblem = $this->accounts->problem($doctor, $logins, $unspoken->has($id), $waitHours);

            return ['id' => $id, 'doctorName' => $doctor->name, 'readyTaka' => $taka, 'waitingTaka' => $waiting[$id] ?? 0, 'account' => self::account($doctor->account),
                'problem' => $problem, 'isAsked' => $isAsked, 'isAccountAsked' => $isAccountAsked, 'isOwnSide' => $own[$doctor->userId],
                'accountProblem' => $isAccountAsked ? null : $accountProblem,
                'changeAccountUrl' => $accountProblem === null && ! $isAccountAsked && $mayAsk && ! $own[$doctor->userId] ? MoneyAddress::leftAccount($id) : null,
                'askUrl' => $problem === null && ! $isAsked && $mayAsk && ! $own[$doctor->userId] ? MoneyAddress::lastPayout($id) : null];
        }, $some), 'hasMore' => count($owed) > self::LEFT];
    }

    /** @return array{id: string, status: string, scheduledFor: string, totalTaka: int, itemsCount: int, url: string} BatchRow */
    public static function batch(PayoutRun $run): array
    {
        return ['id' => $run->id, 'status' => $run->status, 'scheduledFor' => $run->scheduled_for->format('Y-m-d'), 'totalTaka' => $run->total_taka,
            'itemsCount' => (int) $run->getAttribute('items_count'), 'url' => MoneyAddress::batch($run->id)];
    }

    /** @return array<string, mixed> BatchPage */
    public function whole(User $viewer, PayoutRun $run): array
    {
        $items = PayoutItem::query()->where('payout_run_id', $run->id)->orderBy('id')->get();
        $doctorIds = array_values(array_map(strval(...), $items->pluck('doctor_id')->unique()->all()));
        $doctors = $this->doctors->of($doctorIds);
        $isOwn = in_array(true, $this->own($viewer, $doctors), true);
        $may = static fn (string $key): bool => ! $isOwn && Gate::forUser($viewer)->allows($key);
        $stopped = PayoutHold::query()->whereIn('doctor_id', $doctorIds)->whereNull('lifted_at')->pluck('doctor_id')->flip();
        $ready = $this->balance->readyOf($doctorIds);
        // Only who pays needs the whole number. An admin who approves compares the name and the last digits.
        $mayRead = ! $isOwn && Gate::forUser($viewer)->check(ReadItemAccount::KEYS) && $run->status === 'approved';
        $mayMark = $may('payments.payout_items.mark_paid') && $run->status !== 'draft';
        $names = StaffNames::of(new Collection([$run->created_by, $run->approved_by]));
        $asked = $this->people->waitingSince(ItemFailed::KIND, array_values(array_map(strval(...), $items->modelKeys())));
        $isMaker = $this->people->isSamePerson($viewer->id, $run->created_by);

        return [
            'batch' => [...self::batch($run->loadCount('items')), 'madeBy' => $names[$run->created_by] ?? null, 'approvedBy' => $names[$run->approved_by] ?? null],
            'items' => array_values($items->map(function (PayoutItem $item) use ($run, $doctors, $stopped, $ready, $mayRead, $mayMark, $asked): array {
                $account = PayoutAccount::read($item->account_enc);
                $isPending = $item->status === 'pending';
                $since = $asked[$item->id] ?? null;
                $address = static fn (string $what): string => MoneyAddress::batch($item->payout_run_id)."/items/{$item->id}/{$what}";

                return ['id' => $item->id, 'doctorName' => $doctors[$item->doctor_id]->name, 'amountTaka' => $item->amount_taka, 'status' => $item->status,
                    'account' => self::account($account), 'accountUrl' => $mayRead && $isPending && $account !== null ? $address('account') : null, 'last4' => $item->account_last4,
                    'reference' => $item->reference, 'markedAt' => $item->marked_at?->toIso8601ZuluString(), 'returnedAt' => $item->returned_at?->toIso8601ZuluString(),
                    'notices' => $isPending ? self::notices($run, $doctors[$item->doctor_id], $account, $stopped->has($item->doctor_id), $ready[$item->doctor_id] ?? 0) : [],
                    'waitsSince' => $since?->toIso8601ZuluString(),
                    'paidUrl' => $mayMark && $isPending ? $address('paid') : null, 'failedUrl' => $mayMark && $isPending && $since === null ? $address('failed') : null,
                    'returnedUrl' => $mayMark && $since === null && $item->status === 'paid' && $item->returned_at === null ? $address('returned') : null];
            })->all()),
            'isOwnSide' => $isOwn,
            'isMaker' => $isMaker,
            'approveUrl' => $run->status === 'draft' && ! $isMaker && $may('payments.payout_runs.approve') ? MoneyAddress::batch($run->id).'/approve' : null,
            'cancelUrl' => $run->status === 'draft' && ($may('payments.payout_runs.create') || $may('payments.payout_runs.approve')) ? MoneyAddress::batch($run->id).'/cancel' : null,
            'bankListUrl' => $mayRead && $items->contains('status', 'pending') ? MoneyAddress::batch($run->id).'/bank-list' : null,
            'listUrl' => MoneyAddress::BATCHES,
        ];
    }

    /**
     * What happened to a doctor since the batch was made or approved. After the approval nothing of it refuses the line, because the money may be on its
     * way: whoever sends it has to read this first.
     *
     * @return list<string> ItemNotice
     */
    private static function notices(PayoutRun $run, DoctorPayee $doctor, ?PayoutAccount $copied, bool $isStopped, int $readyTaka): array
    {
        $isOther = $doctor->account === null || ! $doctor->account->isSameAs($copied);

        return array_values(array_filter([
            $isStopped ? 'payouts_stopped' : null,
            $isOther ? ($run->status === 'draft' ? 'make_anew' : 'account_changed') : null,
            $readyTaka < 0 ? 'below_zero' : null,
        ]));
    }

    /** @return array{method: string, holder: string, provider: string, branch: string|null, last4: string}|null */
    public static function account(?PayoutAccount $account): ?array
    {
        return $account === null ? null : ['method' => $account->method, 'holder' => $account->holder, 'provider' => $account->provider, 'branch' => $account->branch, 'last4' => $account->last4()];
    }

    /**
     * @param  array<string, DoctorPayee>  $doctors
     * @return array<string, bool> login of each doctor => is it the viewer's own side
     */
    private function own(User $viewer, array $doctors): array
    {
        $rows = array_values(array_map(static fn (DoctorPayee $doctor): array => [$doctor->userId, null], $doctors));
        $own = $this->ownSide->of($viewer, $rows);
        $found = [];
        foreach ($rows as [$userId]) {
            $found[$userId] = $own[OwnSide::key($userId, null)] ?? false;
        }

        return $found;
    }
}
