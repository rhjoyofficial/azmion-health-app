<?php

declare(strict_types=1);

namespace App\Modules\Payments\Listeners;

use App\Core\Notify\NotificationLink;
use App\Modules\Payments\Events\WithdrawalMoved;
use App\Modules\Payments\Models\WithdrawalRequest;
use App\Modules\Payments\Support\MoneyNotices;

/** One notice per step of a withdrawal (plan-WP-13 decision 49): finance hears that one waits, the doctor hears the rest. */
final readonly class TellAboutWithdrawal
{
    public function __construct(private MoneyNotices $notices) {}

    public function handle(WithdrawalMoved $event): void
    {
        $request = WithdrawalRequest::query()->with('payoutItem')->findOrFail($event->requestId);
        if ($request->status === 'requested') {
            $this->notices->finance('payments.withdrawals.decide', MoneyNotices::FOR_FINANCE_REQUEST, new NotificationLink('withdrawal_request', $request->id));

            return;
        }
        $key = match ($request->status) {
            'approved' => MoneyNotices::WITHDRAWAL_APPROVED,
            'rejected' => MoneyNotices::WITHDRAWAL_REFUSED,
            'paid' => $request->payoutItem?->returned_at === null ? MoneyNotices::WITHDRAWAL_PAID : MoneyNotices::WITHDRAWAL_FAILED,
            'failed' => MoneyNotices::WITHDRAWAL_FAILED,
            default => null,
        };
        if ($key !== null) {
            $this->notices->doctor($request->doctor_id, $key, $request->id);
        }
    }
}
