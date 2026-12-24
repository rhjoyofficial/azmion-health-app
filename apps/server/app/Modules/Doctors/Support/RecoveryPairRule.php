<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Audit\AuditActorReader;
use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Enums\RecoveryStep;
use App\Modules\Doctors\Events\DoctorPhoneChanged;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Actions\ResetSecondStep;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\SecurityNotices;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * What the change of a doctor's number and the reset of the PIN share (plan-WP-11 decision 50): whoever does both holds the
 * login. So both on one doctor inside `doctors.account_recovery.second_admin_hours` need two different admins, in either
 * order. The window is never shorter than the time a reset leaves the account open for a new PIN, whatever the setting says:
 * else one admin could reset, wait, change the number and set the PIN on the new one. Each Action calls open() first and
 * close() last, inside one transaction.
 *
 * A login that was locked after a change of the number (the link "this was not me") is the alarm of the owner about that
 * change. The admin who made it does not answer it, however much time went by: no unlock (openLocked), no new PIN and no
 * further number (open) while the login is locked. With one active admin it stays locked until there is a second one.
 */
final class RecoveryPairRule
{
    /** The name of the set behind a version (ETag::ofSet). */
    private const string SET = 'doctor_recovery';

    public function __construct(
        private readonly SecondStepLock $lock,
        private readonly ReviewGuard $guard,
        private readonly NotSelfRule $self,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
        private readonly AuditActorReader $trail,
    ) {}

    /**
     * Takes the login and then the doctor (decision 31), and says whether this is the second half of a pair. Also says no while
     * the owner's alarm about a change by this admin stands: one more change would make the lock older than the last one.
     *
     * @param  string|null  $expected  the version of this step the page showed
     * @return array{0: Doctor, 1: bool} the doctor as read under the locks; true: another admin did the other step just now
     *
     * @throws DoctorProblem 409 `second_admin_required` when that admin is this one or the alarm is about them, 403 `own_record`
     * @throws AuthorizationException|ModelNotFoundException|StaleWrite
     */
    public function open(User $actor, string $doctorId, RecoveryStep $step, ?string $expected): array
    {
        $doctor = $this->lockRows($doctorId);
        $this->guard->stillHolds($actor, $step->key());
        $this->self->assertNotSelf($actor, $doctorId);
        if (! ETag::matches($expected, self::version($doctorId, $step))) {
            throw new StaleWrite;
        }
        if (self::isAlarmAbout($actor, $doctor)) {
            throw self::refuse('second_admin_required');
        }

        return [$doctor, $this->isPaired($actor, $doctor, $step->other())];
    }

    /**
     * The same for the unlock: takes the rows and says no to a login that is not locked and to the admin the alarm is about.
     *
     * @param  string|null  $expected  lockVersion, as the page showed it
     *
     * @throws DoctorProblem 409 `login_not_locked`, `unlock_other_admin`, 403 `own_record`
     * @throws AuthorizationException|ModelNotFoundException|StaleWrite
     */
    public function openLocked(User $actor, string $doctorId, ?string $expected): Doctor
    {
        $doctor = $this->lockRows($doctorId);
        $this->guard->stillHolds($actor, PermissionKeys::USERS_UNLOCK);
        $this->self->assertNotSelf($actor, $doctorId);
        if (DB::table('users')->where('id', $doctor->user_id)->value('status') !== 'locked') {
            throw self::refuse('login_not_locked');
        }
        if (! ETag::matches($expected, self::lockVersion($doctorId))) {
            throw new StaleWrite;
        }

        return self::isAlarmAbout($actor, $doctor) ? throw self::refuse('unlock_other_admin') : $doctor;
    }

    /**
     * Is the login locked since this admin changed its number? Every lock leaves an event, on a locked login too, so the newest
     * one tells. When it is not kept any more (`retention.auth_events.days`) the answer is yes. A lock from before the change
     * says nothing about it.
     */
    private static function isAlarmAbout(User $actor, Doctor $doctor): bool
    {
        return DB::table('doctors as d')->join('users as u', 'u.id', '=', 'd.user_id')
            ->where('d.id', $doctor->id)->where('d.phone_changed_by', $actor->id)->where('u.status', 'locked')
            ->whereRaw("coalesce((SELECT max(e.occurred_at) FROM auth_events e WHERE e.user_id = u.id AND e.event = 'account_locked') >= d.phone_changed_at, true)")
            ->exists();
    }

    private function lockRows(string $doctorId): Doctor
    {
        $login = DB::table('doctors')->where('id', $doctorId)->whereNull('erased_at')->value('user_id');
        if (! is_string($login)) {
            throw (new ModelNotFoundException)->setModel(Doctor::class, [$doctorId]);
        }
        $this->lock->lockUser($login);
        // A real write: at REPEATABLE READ whoever waited here starts again with a fresh view.
        DB::update('UPDATE doctors SET updated_at = updated_at WHERE id = ?::uuid', [$doctorId]);

        return Doctor::query()->whereNull('erased_at')->findOrFail($doctorId);
    }

    /**
     * Leaves the mark and the audit row, and does what a pair asks for: the notice to every admin, the row of the first step
     * named in the second, the event on which payouts wait.
     *
     * @param  array<string, string|null>  $facts  for the audit row
     */
    public function close(User $actor, Doctor $doctor, RecoveryStep $step, bool $isPaired, string $reason, array $facts = []): void
    {
        $now = $this->clock->now();
        DB::table('doctors')->where('id', $doctor->id)
            ->update(["{$step->value}_at" => $this->lock->time($now), "{$step->value}_by" => $actor->id]);
        $this->audit->audit($step->auditAction(), $doctor, [], [
            ...$facts, ...($isPaired ? ['paired_audit_id' => $this->trail->lastId('doctors', $doctor->id, $step->other()->auditAction())] : []),
        ], $reason);

        if ($isPaired) {
            SecurityNotices::sendToAdminsAfterCommit('security.doctor_recovery_paired');
        }
        // A reset alone does not touch the number: nobody waits for it.
        $changedAt = $step === RecoveryStep::Phone ? $now : $doctor->getAttribute('phone_changed_at');
        if ($changedAt instanceof CarbonImmutable && ($step === RecoveryStep::Phone || $isPaired)) {
            event(new DoctorPhoneChanged($doctor->id, $changedAt, $isPaired));
        }
    }

    /**
     * What the page sends back with a step: it changes with that step alone. The row of the doctor would be too wide here: a
     * number changed by one admin and a reset by another at the same instant are both wanted (race 31).
     */
    public static function version(string $doctorId, RecoveryStep $step): string
    {
        $mark = DB::table('doctors')->where('id', $doctorId)
            ->selectRaw("extract(epoch FROM {$step->value}_at)::text AS mark")->value('mark');

        return ETag::ofSet(self::SET, [$step->value, strtolower($doctorId), is_string($mark) ? $mark : 'never']);
    }

    /**
     * What the page sends back with an unlock: it changes with every lock and with the number, so nobody lifts a lock, or lets
     * in a number, that their page did not show.
     */
    public static function lockVersion(string $doctorId): string
    {
        $row = DB::table('doctors as d')->where('d.id', $doctorId)->selectRaw("extract(epoch FROM d.phone_changed_at)::text AS moved,
            (SELECT extract(epoch FROM max(e.occurred_at))::text FROM auth_events e WHERE e.user_id = d.user_id AND e.event = 'account_locked') AS locked")->first();

        return ETag::ofSet(self::SET, ['login_locked', strtolower($doctorId), 'moved '.($row->moved ?? 'never'), 'locked '.($row->locked ?? 'never')]);
    }

    private function isPaired(User $actor, Doctor $doctor, RecoveryStep $other): bool
    {
        $at = $doctor->getAttribute("{$other->value}_at");
        $hours = max($this->settings->int('doctors.account_recovery.second_admin_hours'), ResetSecondStep::ENROL_WINDOW_HOURS);
        if (! $at instanceof CarbonImmutable || ! $at->greaterThan($this->clock->now()->subHours($hours))) {
            return false;
        }

        return $doctor->getAttribute("{$other->value}_by") !== $actor->id ? true : throw self::refuse('second_admin_required');
    }

    private static function refuse(string $problem): DoctorProblem
    {
        return new DoctorProblem($problem, 409, 'form', 'doctors_admin');
    }
}
