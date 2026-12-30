<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Alerts;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\FormerFamily;
use App\Modules\Accounts\Support\PersonFacts;
use App\Modules\Accounts\Support\PersonNames;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Support\AlertDesk;
use App\Modules\Vault\Support\AlertPhone;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The one number the doctor who has the alert may call (plan-WP-18 decision 38): the person's own, or for somebody without a login the number
 * of the family manager who typed the value, else of the first who manages them. Never a caregiver's: the family has not chosen them to hear
 * of a dangerous value from a doctor. It is asked for by a button, and every look stands in both logs.
 */
final readonly class ShowAlertPhone
{
    public function __construct(
        private AlertDesk $desk,
        private PersonFacts $facts,
        private Families $families,
        private FormerFamily $former,
        private PersonNames $names,
        private AuditLogger $audit,
        private AccessLogger $access,
    ) {}

    public function handle(User $user, string $alertId): AlertPhone
    {
        $alert = $this->desk->find($user, $alertId);
        if (! AlertDesk::isTheirs($alert, ApprovedDoctor::idOf($user))) {
            throw new NotFoundHttpException;
        }
        $value = $alert->observation()->firstOrFail();
        $phone = $this->phoneOf($value);
        $this->audit->audit('vault.alert.phone_shown', $alert, after: ['has_number' => $phone->number !== null, 'is_own_number' => $phone->isOwn]);
        $this->access->log($value->person_id, $alert, AccessBasis::StaffPermission);

        return $phone;
    }

    private function phoneOf(Observation $value): AlertPhone
    {
        $facts = $this->facts->forDuty($value->person_id);
        if ($facts?->loginId !== null) {
            return new AlertPhone($facts->phone, $facts->name, true);
        }
        foreach ($this->managers($value) as $other) {
            if (is_string($other->phone_enc) && $other->phone_enc !== '') {
                return new AlertPhone($other->phone_enc, $this->names->ofLogins([$other->id])[$other->id] ?? null, false);
            }
        }

        return new AlertPhone(null, null, false);
    }

    /** @return list<User> who manages the person, the one who typed the value first; also the one who did when the person was removed since */
    private function managers(Observation $value): array
    {
        $managers = $this->families->managersOfId($value->person_id);
        $typedBy = array_find($managers, static fn (User $user): bool => $user->id === $value->entered_by);
        if ($typedBy === null) {
            $before = User::query()->where('status', 'active')->find($value->entered_by);
            $typedBy = $before !== null && $this->former->manages($before, $value->person_id) ? $before : null;
        }

        return $typedBy === null ? $managers : [$typedBy, ...array_filter($managers, static fn (User $user): bool => $user->id !== $typedBy->id)];
    }
}
