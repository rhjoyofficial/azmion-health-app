<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use App\Models\User;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Support\PaymentProblem;
use Illuminate\Auth\Access\AuthorizationException;

/** What we give away and a second person agrees to (plan-WP-14 decision 9): kept with all requests about money, done by the module that owns it. */
interface PerkTerms
{
    /** `money_approvals.kind`: what a coupon can cost at most. */
    public const string COUPON = 'coupon_cost';

    /** `money_approvals.kind`: a step goes on, or gives more. */
    public const string STEP = 'step_terms';

    /**
     * The second person answers; yes and the change are one transaction.
     *
     * @throws PaymentProblem nothing_waits, second_person_same, asker_may_not, step_twice (409)
     * @throws AuthorizationException
     */
    public function decide(User $by, MoneyApproval $asked, bool $agrees): void;

    /**
     * What exactly each request asks for, in one sentence.
     *
     * @param  iterable<MoneyApproval>  $asked
     * @return array<string, string> by the id of the request
     */
    public function lines(iterable $asked): array;
}
