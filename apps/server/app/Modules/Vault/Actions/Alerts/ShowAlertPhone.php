<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Alerts;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\PersonFacts;
use App\Modules\Accounts\Support\PersonNames;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Support\AlertDesk;
use App\Modules\Vault\Support\AlertPhone;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The one number the doctor who has the alert may call (plan-WP-18 decision 38): the person's own, or for somebody without a login the number
 * of whoever typed the value, else of whoever answers for them. It is asked for by a button, and every look stands in both logs.
 */
final readonly class ShowAlertPhone
{
    public function __construct(
        private AlertDesk $desk,
        private PersonFacts $facts,
        private Families $families,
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
        // Also when they do not manage the family any more: this is who saw the person last.
        $others = [User::query()->find($value->entered_by), ...$this->families->managersOfId($value->person_id)];
        foreach (array_filter($others) as $other) {
            if (is_string($other->phone_enc) && $other->phone_enc !== '') {
                return new AlertPhone($other->phone_enc, $this->names->ofLogins([$other->id])[$other->id] ?? null, false);
            }
        }

        return new AlertPhone(null, null, false);
    }
}
