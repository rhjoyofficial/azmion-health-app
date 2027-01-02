<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Payments\Actions\Withdrawals\DecideWithdrawal;
use App\Modules\Payments\Contracts\DoctorPayee;
use App\Modules\Payments\Contracts\DoctorPayees;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\PayoutItem;
use App\Modules\Payments\Models\WithdrawalRequest;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What a doctor sees of the own money (FR-DPT-05, plan-WP-13 decision 37): sums, withdrawals and duty hours, for the website and the app. Never
 * which consult waits or was taken back, nor why: the money would tell them who complained. Who asks gets the answer from finance.
 */
final readonly class OwnEarnings
{
    /** The last duty shifts that stand on the page. */
    private const int SHIFTS = 10;

    public function __construct(private DoctorPayees $doctors, private DoctorBalance $balance, private SettingsService $settings) {}

    /** @throws NotFoundHttpException this login is no doctor */
    public function doctor(User $user): DoctorPayee
    {
        $id = $this->doctors->doctorOf($user->id) ?? throw new NotFoundHttpException;

        return $this->doctors->of([$id])[$id] ?? throw new NotFoundHttpException;
    }

    /** @return array{readyTaka: int, waitingTaka: int, inPayoutTaka: int, paidTaka: int, minimumTaka: int, missingTaka: int, holdDays: int} */
    public function sums(string $doctorId): array
    {
        $ready = $this->balance->ready($doctorId);
        $minimum = $this->settings->int('payouts.min_withdrawal_taka');

        return [
            'readyTaka' => $ready,
            'waitingTaka' => $this->balance->waiting($doctorId),
            'inPayoutTaka' => $this->balance->inPayout($doctorId),
            'paidTaka' => (int) PayoutItem::query()->where('doctor_id', $doctorId)->where('status', 'paid')->whereNull('returned_at')->sum('amount_taka'),
            'minimumTaka' => $minimum,
            'missingTaka' => max(0, $minimum - $ready, 1 - $ready),
            'holdDays' => $this->settings->int('payouts.earnings_hold_days'),
        ];
    }

    /** @return Paginated<WithdrawalRequest> newest first; the ids are made in the order of time */
    public function withdrawals(string $doctorId, ListQuery $query): Paginated
    {
        return $query->defaultSort('-id')->cursor(WithdrawalRequest::query()->with('payoutItem')->where('doctor_id', $doctorId));
    }

    /** @return array{id: string, amountTaka: int, state: string, askedAt: string, reason: string|null, isOurReason: bool, paidAt: string|null, accountLast4: string|null, reference: string|null} */
    public static function row(WithdrawalRequest $request): array
    {
        $item = $request->payoutItem;
        $isPaid = $item?->status === 'paid';

        return [
            'id' => $request->id,
            'amountTaka' => $request->amount_taka,
            // It came back from the bank after it was paid: for the doctor that is a payment that failed.
            'state' => $item?->returned_at === null ? $request->status : 'failed',
            'askedAt' => $request->created_at->toIso8601ZuluString(),
            'reason' => $request->status === 'rejected' ? $request->reject_reason : null,
            // A word of our own list, not a sentence of finance.
            'isOurReason' => $request->status === 'rejected' && $request->reject_reason === DecideWithdrawal::NOT_COVERED,
            'paidAt' => $isPaid ? $item->marked_at?->toIso8601ZuluString() : null,
            'accountLast4' => $item?->account_last4,
            'reference' => $isPaid ? $item->reference : null,
        ];
    }

    /** @return list<array{id: string, endedAt: string, taka: int, isReady: bool, readyAt: string|null}> the last duty shifts; no patient stands behind them */
    public function shifts(string $doctorId): array
    {
        return array_values(DoctorEarning::query()->where('doctor_id', $doctorId)->where('kind', 'shift')->orderByDesc('id')->limit(self::SHIFTS)->get()
            ->map(static fn (DoctorEarning $row): array => [
                'id' => $row->id, 'endedAt' => $row->earned_at->toIso8601ZuluString(), 'taka' => $row->share_taka - $row->clawed_back_taka,
                'isReady' => $row->released_at !== null, 'readyAt' => $row->release_at?->toIso8601ZuluString(),
            ])->all());
    }
}
