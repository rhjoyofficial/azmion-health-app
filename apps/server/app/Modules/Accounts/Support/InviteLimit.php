<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Http\RateLimits;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * `rate_limits.invites` per inviting account (plan-WP-08 decisions 14 and 41), counted by the two inviting Actions and
 * not on their routes (review RW8A-SEC, L8): after the form and the step-up, so that neither a typo nor a refused step-up
 * spends one, and before the number is looked up, so that every guess at a number costs one, refused or not.
 */
final class InviteLimit
{
    public function __construct(private readonly Request $request) {}

    /** @throws HttpResponseException 429 `too_many_attempts`, the answer the routes gave before */
    public function count(User $actor): void
    {
        [$count, $minutes] = RateLimits::accountPair('invites');
        $key = "invites:{$actor->id}";
        if (RateLimiter::hit($key, $minutes * 60) > $count) {
            throw new HttpResponseException(RateLimits::tooMany($this->request, ['Retry-After' => max(1, RateLimiter::availableIn($key))]));
        }
    }
}
