<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Assist;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Audit\AuditContext;
use App\Core\Audit\AuditLogger;
use App\Core\Crypto\BlindIndex;
use App\Core\Http\RateLimits;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\HelpedPeople;
use App\Modules\Foundation\Support\CodeProblem;

/**
 * The look-up of a health worker (plan-WP-24 decision 21, T55): one whole number, and the answer is somebody or nobody. The route counts the
 * look-ups of the worker, this counts those of the number, whoever asks and whether or not somebody has it, before anything is read. Each
 * one stands in the audit log without the number; the person who was found also sees it under "who opened my record".
 */
final readonly class LookUpPatient
{
    public function __construct(private HelpedPeople $people, private AuditLogger $audit, private AccessLogger $access, private AuditContext $context) {}

    /**
     * @param  string  $phone  E.164
     *
     * @throws CodeProblem too many look-ups of this number today
     */
    public function handle(User $worker, string $phone): ?Person
    {
        $phoneHash = BlindIndex::of(BlindIndex::PHONE, $phone);
        $wait = RateLimits::hitPhone('hw_lookup', 'per_phone', $phoneHash);
        if ($wait !== null) {
            throw CodeProblem::tooManyAttempts($wait);
        }
        $found = $this->people->holder($worker, $phoneHash);
        $this->context->setActorRole('HW');
        $this->audit->audit('assist.looked_up', $worker, [], ['has_match' => $found !== null]);
        if ($found !== null) {
            $this->access->log($found->id, $found, AccessBasis::StaffPermission);
        }

        return $found;
    }
}
