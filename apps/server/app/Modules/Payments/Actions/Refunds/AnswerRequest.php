<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Refunds;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\RefundRequest;
use App\Modules\Payments\Support\MoneyNotices;
use App\Modules\Payments\Support\MoneyRights;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Finance answers "please give me my money back" with a sentence (plan-WP-13 decision 26). The other answer is the refund itself
 * (RefundByHand, DecideRefund). The sentence stands on the page of the patient, and in no notice and no log.
 */
final class AnswerRequest
{
    public function __construct(private readonly TwoPeople $people, private readonly AuditLogger $audit, private readonly MoneyNotices $notices) {}

    /**
     * @param  string  $answer  for the patient, 10 letters or more
     *
     * @throws PaymentProblem own_money, nothing_waits (409)
     * @throws AuthorizationException
     * @throws NotFoundHttpException
     */
    public function handle(User $by, string $requestId, string $answer): void
    {
        Gate::forUser($by)->authorize(MoneyRights::HAND_REFUND);
        $request = RefundRequest::query()->findOr($requestId, static fn () => throw new NotFoundHttpException);
        $basket = Checkout::query()->findOrFail($request->checkout_id);
        $this->people->assertNotOwn($by, $basket->payer_user_id, $basket->person_id);

        DB::transaction(function () use ($request, $answer): void {
            // Of two who press at once, and of a refund that was the answer meanwhile, the first one counts.
            if (RefundRequest::query()->whereKey($request->id)->where('status', 'open')->update(['status' => 'answered', 'answer' => $answer]) === 0) {
                throw new PaymentProblem('nothing_waits');
            }
            $this->audit->audit('refund_request.answered', $request, ['status' => 'open'], ['status' => 'answered', 'checkout_id' => $request->checkout_id]);
            DB::afterCommit(fn () => $this->notices->payer($request->checkout_id, MoneyNotices::REQUEST_ANSWERED, $request->id));
        }, 3);
    }
}
