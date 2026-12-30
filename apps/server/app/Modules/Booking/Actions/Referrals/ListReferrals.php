<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Referrals;

use App\Core\Audit\AccessLogger;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Booking\Enums\ReferralStatus;
use App\Modules\Booking\Models\Referral;
use App\Modules\Booking\Support\ReferralAccess;
use App\Modules\Doctors\Support\FreeSlots;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The referrals of a person, newest first, one of them, and how many wait. Whoever reads them for somebody else leaves a line in the access log. */
final class ListReferrals
{
    public function __construct(private readonly ReferralAccess $access, private readonly AccessLogger $accessLog, private readonly Clock $clock) {}

    /** @return Paginated<Referral> */
    public function handle(User $viewer, string $personId, ListQuery $list): Paginated
    {
        $basis = $this->access->side($viewer, $personId);
        $page = $list->defaultSort('-created_at')->cursor($this->access->of($personId));
        $this->log($basis, $personId, $page->data);

        return $page;
    }

    /** @throws NotFoundHttpException */
    public function one(User $viewer, string $personId, string $referralId): Referral
    {
        $basis = $this->access->side($viewer, $personId);
        $referral = $this->access->find($personId, $referralId);
        $this->log($basis, $personId, [$referral]);

        return $referral;
    }

    /** @return int|null how many wait for an answer; null when there is none at all, or when this basis does not answer them */
    public function waiting(PersonBasis $basis, string $personId): ?int
    {
        if (! ReferralAccess::mayAnswer($basis)) {
            return null;
        }
        $count = $this->access->of($personId)->toBase()->selectRaw('count(*) as total, count(*) FILTER (WHERE status = ? AND expires_at > ?::timestamptz) as waiting',
            [ReferralStatus::Proposed->value, FreeSlots::text($this->clock->now())])->first();

        return $count === null || (int) $count->total === 0 ? null : (int) $count->waiting;
    }

    /** @param  list<Referral>  $read */
    private function log(PersonBasis $basis, string $personId, array $read): void
    {
        if ($basis !== PersonBasis::Own) {
            $this->accessLog->logMany(array_map(fn (Referral $one): array => ['person' => $personId, 'subject' => $one], $read), PersonAccess::accessBasis($basis));
        }
    }
}
