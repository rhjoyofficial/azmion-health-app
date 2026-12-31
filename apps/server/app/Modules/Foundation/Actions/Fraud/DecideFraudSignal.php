<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions\Fraud;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Fraud\FraudAccess;
use App\Modules\Foundation\Models\FraudSignal;
use App\Modules\Foundation\Support\AccessProblem;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Somebody looked at a line and says what it is (plan-WP-25 decision 23): nothing wrong, or confirmed, always with a note. Neither does
 * anything by itself; to lock a login is another action with a right of its own. The line is quiet for `fraud.quiet_days`.
 */
final readonly class DecideFraudSignal
{
    public function __construct(private FraudAccess $access, private SettingsService $settings, private AuditLogger $audit, private Clock $clock) {}

    /**
     * @param  'dismissed'|'confirmed'  $as
     *
     * @throws AccessProblem fraud_decided (409): somebody was quicker; fraud_own_side (409): it is about them or their own family;
     *                       fraud_admin_only (409): no login was found, so nobody can tell whose family it is
     */
    public function handle(User $staff, string $id, string $as, string $note): FraudSignal
    {
        Gate::forUser($staff)->authorize(FraudAccess::KEY);

        return DB::transaction(function () use ($staff, $id, $as, $note): FraudSignal {
            $line = $this->access->find($staff, $id, lock: true);
            if (! $this->access->mayDecide($staff)) {
                throw new AuthorizationException;
            }
            if ($line->status !== 'open') {
                throw new AccessProblem('fraud_decided', 409);
            }
            $logins = $this->access->logins($line);
            $isNobodyFound = $this->access->isNobodyFound($line, $logins);
            if ($isNobodyFound && ! $this->access->isAdmin($staff)) {
                throw new AccessProblem('fraud_admin_only', 409);
            }
            if ($this->access->isOwnSide($staff, $line, $logins)) {
                throw new AccessProblem('fraud_own_side', 409);
            }
            $now = $this->clock->now();
            $line->forceFill(['status' => $as, 'reviewed_by' => $staff->id, 'reviewed_at' => $now, 'decided_note' => trim($note), 'quiet_until' => $now->addDays($this->settings->int('fraud.quiet_days'))])->save();
            $this->audit->audit('fraud_signal.decided', $line, ['status' => 'open'], $isNobodyFound ? ['status' => $as, 'kind' => 'no_login_found'] : ['status' => $as], trim($note));

            return $line;
        }, 2);
    }
}
