<?php

declare(strict_types=1);

namespace App\Modules\Perks\Support;

use App\Core\Http\RateLimits;
use App\Modules\Payments\Support\PaymentProblem;
use Closure;
use Illuminate\Http\Request;

/** Nobody finds a code by trying: only wrong ones stay counted, for the login and for the address (`rate_limits.coupon_check`, plan-WP-14 decision 8). */
final readonly class CodeTries
{
    private const string LIMITER = 'coupon_check';

    public function __construct(private Request $request) {}

    /**
     * Counted before anybody looks, and given back when there is such a code: of many guesses at the same moment all are counted.
     *
     * @template TCode of object
     *
     * @param  Closure(): (TCode|null)  $find
     * @return TCode|null
     *
     * @throws PaymentProblem too_many_codes (429); without a code everything still works
     */
    public function look(string $userId, Closure $find): ?object
    {
        $counts = ['per_account' => $userId, 'per_ip' => RateLimits::ip($this->request)];
        foreach ($counts as $part => $of) {
            $wait = RateLimits::hitPart(self::LIMITER, $part, $of);
            if ($wait !== null) {
                throw new PaymentProblem('too_many_codes', 429, 'coupon', ['retry_after_seconds' => $wait, 'minutes' => intdiv($wait + 59, 60)]);
            }
        }
        $found = $find();
        if ($found !== null) {
            foreach ($counts as $part => $of) {
                RateLimits::giveBack(self::LIMITER, $part, $of);
            }
        }

        return $found;
    }
}
