<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Bank;

use App\Core\Settings\SettingsService;
use App\Modules\Payments\Gateway\BankMessage;
use App\Modules\Payments\Gateway\PaymentDiary;
use App\Modules\Payments\Gateway\SslCommerzAccount;
use App\Modules\Payments\Jobs\CheckPaymentJob;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * The bank tells us that something happened (plan-WP-13 decision 11). It is not believed: a row in the diary, and we ask the bank ourselves.
 * Whoever may send, and with a right signature or not, no money and no state is changed here.
 */
final class NoticeController
{
    public function store(Request $request, SslCommerzAccount $account, PaymentDiary $diary, SettingsService $settings): Response
    {
        $senders = $settings->list('payments.sslcommerz_ipn_ips');
        if ($senders !== [] && ! IpUtils::checkIp((string) $request->ip(), $senders)) {
            Log::warning('payments.notice', ['reason' => 'a sender that is not on the list']);

            return $this->answer(403);
        }
        $message = BankMessage::from($request);
        if ($message === null) {
            return $this->answer(413);
        }
        $payment = $message->payment();
        if ($payment === null) {
            // 200 all the same: whoever asks does not learn which numbers are ours, and the bank does not send it again.
            Log::info('payments.notice', ['reason' => 'a number that is not ours']);

            return $this->answer(200);
        }
        $isSigned = $account->hasSigned($message->body);
        $diary->notice($payment, $message->body, $isSigned);
        if ($isSigned) {
            CheckPaymentJob::soon($payment->id);
        }

        return $this->answer(200);
    }

    private function answer(int $status): Response
    {
        return new Response($status === 200 ? 'OK' : '', $status, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store, private']);
    }
}
