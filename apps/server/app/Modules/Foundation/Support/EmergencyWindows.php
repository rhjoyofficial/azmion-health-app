<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\EmergencyAccessResolver;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Models\EmergencyAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * The rows of the emergency accesses (plan-WP-19 decision 22): the one place that writes one and that says whether it is open. An access is
 * open from its first second until its last, which does not count, for the login that opened it and for nobody else. Nothing makes it longer.
 *
 * Whether somebody may open one is asked by whoever calls open(): the shift, the patient of that shift, the second step.
 */
final readonly class EmergencyWindows implements EmergencyAccessResolver
{
    public function __construct(private SettingsService $settings, private AuditLogger $audit, private AccessLogger $access, private Clock $clock) {}

    /** Inside a transaction, before the notices: when they cannot be written, this is gone too. */
    public function open(User $user, string $actorRole, string $personId, string $contextType, string $contextId, string $reason): EmergencyWindow
    {
        $now = $this->clock->now();
        $row = EmergencyAccess::query()->create([
            'user_id' => $user->id, 'actor_role' => $actorRole, 'person_id' => $personId, 'context_type' => $contextType, 'context_id' => $contextId, 'reason' => $reason,
            'opened_at' => $now, 'expires_at' => $now->addMinutes($this->settings->int('access.emergency_minutes')), 'admin_alerted_at' => $now,
        ]);
        // Without the words of the reason: they stand on the row, for the review.
        $this->audit->audit('emergency_access.opened', $row, after: ['actor_role' => $actorRole, 'context_type' => $contextType, 'context_id' => $contextId, 'expires_at' => $row->expires_at]);

        return EmergencyWindow::of($row);
    }

    /** The open one with this id, of this login. */
    public function find(User $user, string $accessId): ?EmergencyWindow
    {
        $row = Str::isUuid($accessId) ? $this->openOnes($user)->find($accessId) : null;

        return $row === null ? null : EmergencyWindow::of($row);
    }

    public function on(User $user, string $personId): ?EmergencyWindow
    {
        $row = $this->openOnes($user)->where('person_id', $personId)->orderByDesc('expires_at')->first();

        return $row === null ? null : EmergencyWindow::of($row);
    }

    public function hasOpenWindow(User $user, string $personId): bool
    {
        return Str::isUuid($personId) && $this->on($user, $personId) !== null;
    }

    /** The record was shown by this access. */
    public function wasRead(EmergencyWindow $window): void
    {
        $this->access->log($window->personId, EmergencyAccess::query()->findOrFail($window->id), AccessBasis::Emergency, $window->id);
    }

    /** @return Builder<EmergencyAccess> */
    private function openOnes(User $user): Builder
    {
        return EmergencyAccess::query()->where('user_id', $user->id)->where('expires_at', '>', $this->clock->now());
    }
}
