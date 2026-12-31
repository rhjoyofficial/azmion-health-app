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
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * The rows of the emergency accesses (plan-WP-19 decision 22): the one place that writes one and that says whether it is open. An access is
 * open from its first second until its last, which does not count, for the login that opened it and for nobody else. Nothing makes it longer.
 * The end of the shift does not make it shorter: the patient may still be before the doctor, and no new one opens without a shift.
 *
 * It is over at once when the doctor may not work any more: the login is not active, the right to open one is taken away, or the doctor is
 * suspended, has left or was erased. A suspension takes no role away, so the row of the doctor is asked at every look.
 *
 * Whether somebody may open one is asked by whoever calls open(): the shift, the patient of that shift, the second step.
 */
final readonly class EmergencyWindows implements EmergencyAccessResolver
{
    private const string OPEN = 'foundation.emergency_access.open';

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

    /**
     * Where the reason is asked for, as a page of a patient of the shift leads there; null for a login that may not. That the place is of
     * their shift and still open is asked there again.
     *
     * @param  'consult'|'queue_entry'|'critical_alert'|'doctor_chat'  $place
     */
    public static function askUrl(User $user, string $place, string $placeId): ?string
    {
        return Gate::forUser($user)->allows(self::OPEN) ? "/console/emergency-access/ask?place={$place}&place_id={$placeId}" : null;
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
        return EmergencyAccess::query()->where('user_id', $user->id)->where('expires_at', '>', $this->clock->now())
            ->whereExists(static fn (QueryBuilder $login) => $login->selectRaw('1')->from('users')->whereColumn('users.id', 'emergency_accesses.user_id')->where('users.status', 'active'))
            ->whereExists(static fn (QueryBuilder $right) => $right->selectRaw('1')->from('user_roles as held')->join('role_permissions as rp', 'rp.role_id', '=', 'held.role_id')
                ->join('permissions as p', 'p.id', '=', 'rp.permission_id')->whereColumn('held.user_id', 'emergency_accesses.user_id')->whereNull('held.revoked_at')->where('p.key', self::OPEN))
            ->where(static fn (Builder $who) => $who->whereExists(self::doctorOf(static fn (QueryBuilder $one) => $one->where('status', 'approved')->whereNull('erased_at')))
                // A supervisor who is no doctor has the role alone; one who is a doctor must be an approved one.
                ->orWhere(static fn (Builder $supervisor) => $supervisor->where('actor_role', 'duty_supervisor')->whereNotExists(self::doctorOf())));
    }

    /** @return Closure(QueryBuilder): mixed */
    private static function doctorOf(?Closure $only = null): Closure
    {
        return static function (QueryBuilder $doctor) use ($only): void {
            $doctor->selectRaw('1')->from('doctors')->whereColumn('doctors.user_id', 'emergency_accesses.user_id');
            $only?->__invoke($doctor);
        };
    }
}
