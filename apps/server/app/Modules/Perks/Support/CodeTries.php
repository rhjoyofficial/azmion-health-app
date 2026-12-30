<?php

declare(strict_types=1);

namespace App\Modules\Perks\Support;

use App\Core\Http\RateLimits;
use App\Modules\Payments\Support\PaymentProblem;
use Illuminate\Http\Request;

/** Nobody finds a code by trying: only wrong ones are counted, for the login and for the address (`rate_limits.coupon_check`, plan-WP-14 decision 8). */
final readonly class CodeTries
{
    private const string LIMITER = 'coupon_check';

    public function __construct(private Request $request) {}

    /** @throws PaymentProblem too_many_codes (429); without a code everything still works */
    public function assertMayTry(string $userId): void
    {
        $wait = RateLimits::waitAfterWrong(self::LIMITER, $this->request, $userId);
        if ($wait !== null) {
            throw new PaymentProblem('too_many_codes', 429, 'coupon', ['retry_after_seconds' => $wait, 'minutes' => intdiv($wait + 59, 60)]);
        }
    }

    public function wrong(string $userId): void
    {
        RateLimits::hitWrong(self::LIMITER, $this->request, $userId);
    }
}
