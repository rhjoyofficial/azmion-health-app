<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Roster;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Time\Clock;
use App\Core\Time\DateFormat;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\CalendarLock;
use App\Modules\Doctors\Support\DoctorNotices;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\NotSelfRule;
use App\Modules\Doctors\Support\ShiftDesk;
use App\Modules\Foundation\Actions\GrantRole;
use App\Modules\Foundation\Actions\RevokeRole;
use App\Modules\Foundation\Support\AccessGuard;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Foundation\Support\SecondStepLock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/**
 * An admin gives and takes the two duty roles (plan-WP-11 decision 57), never their own. The locks are the ones a seat and
 * the duty switch take: a role is never taken while the doctor is getting a seat for it or going on duty with it.
 */
final class SetDoctorDutyRoles
{
    /** The name of the set behind the version (ETag::ofSet). */
    public const string SET = 'doctor_duty_roles';

    public function __construct(
        private readonly AccessGuard $guard,
        private readonly NotSelfRule $self,
        private readonly SecondStepLock $lock,
        private readonly GrantRole $grant,
        private readonly RevokeRole $revoke,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>  $roles  the roles the doctor holds afterwards: none, DUT, SUP or both
     * @param  string|null  $expected  the version of the set the page showed
     *
     * @throws DoctorProblem|StaleWrite
     */
    public function handle(User $actor, Doctor $doctor, array $roles, ?string $expected, string $reason): void
    {
        $reason = $this->guard->check($actor, PermissionKeys::ROLES_MANAGE, $reason);
        $roles = array_values(array_unique($roles));
        if (array_diff($roles, self::codes()) !== []) {
            throw new InvalidArgumentException('Only the duty roles are given here.');
        }

        DB::transaction(function () use ($actor, $doctor, $roles, $expected, $reason): void {
            $this->lock->lockUser($doctor->user_id);
            $status = DB::scalar('UPDATE doctors SET updated_at = updated_at WHERE id = ?::uuid RETURNING status', [$doctor->id]);
            CalendarLock::take($doctor->id);
            $this->self->assertNotSelf($actor, $doctor->id);
            if ($status !== DoctorStatus::Approved->value) {
                throw ShiftDesk::refuse('not_approved', 409, 'roles');
            }

            $held = self::held($doctor->user_id);
            if (! ETag::matches($expected, ETag::ofSet(self::SET, array_keys($held)))) {
                throw new StaleWrite;
            }
            $before = array_values($held);
            $added = array_values(array_diff($roles, $before));
            $removed = array_values(array_diff($before, $roles));
            if ($added === [] && $removed === []) {
                return;
            }
            foreach ($removed as $code) {
                $this->assertNotOnShift($doctor->id, $code);
            }

            $account = User::query()->findOrFail($doctor->user_id);
            foreach ($removed as $code) {
                $this->revoke->handle($account, $code);
            }
            foreach ($added as $code) {
                $this->grant->handle($account, $code, $actor);
            }
            $this->audit->audit('doctor.duty_roles_changed', $doctor, $this->flags($before), $this->flags($roles), $reason);
            DoctorNotices::sendAfterCommit($doctor->user_id, 'doctor.duty_roles_changed', [
                'date' => DateFormat::date(DhakaTime::toDhaka($this->clock->now())),
            ]);
        }, 3);
    }

    /** What the page sends back as `expected`. */
    public static function version(string $userId): string
    {
        return ETag::ofSet(self::SET, array_keys(self::held($userId)));
    }

    /** @return array<string, string> role id => DUT or SUP, the active grants */
    public static function held(string $userId): array
    {
        /** @var array<string, string> $held */
        $held = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.user_id', $userId)->whereNull('user_roles.revoked_at')->whereIn('roles.code', self::codes())
            ->orderBy('roles.code')->pluck('roles.code', 'user_roles.role_id')->all();

        return $held;
    }

    /** @return list<string> */
    public static function codes(): array
    {
        return array_map(fn (MemberRole $role): string => $role->roleCode(), MemberRole::cases());
    }

    private function assertNotOnShift(string $doctorId, string $code): void
    {
        $seat = $code === MemberRole::Supervisor->roleCode() ? MemberRole::Supervisor : MemberRole::DutyDoctor;
        $shifts = DB::select(<<<'SQL'
            SELECT s.id, s.starts_at, s.ends_at FROM duty_shift_members m JOIN duty_shifts s ON s.id = m.duty_shift_id
             WHERE m.doctor_id = ?::uuid AND m.role = ? AND m.checked_out_at IS NULL AND s.published_at IS NOT NULL
               AND s.status IN ('planned','active') AND s.ends_at > ?::timestamptz ORDER BY s.starts_at
            SQL, [$doctorId, $seat->value, $this->clock->now()->format('Y-m-d H:i:s.uP')]);
        if ($shifts !== []) {
            $iso = fn (string $at): string => DhakaTime::toDhaka(CarbonImmutable::parse($at))->toIso8601String();
            throw new DoctorProblem('on_live_shift', 409, 'roles', 'roster', ['shifts' => array_map(fn (stdClass $row): array => [
                'id' => $row->id, 'startsAt' => $iso($row->starts_at), 'endsAt' => $iso($row->ends_at),
            ], $shifts)]);
        }
    }

    /**
     * Yes and no per role: a clear word in the audit log.
     *
     * @param  list<string>  $codes
     * @return array{is_duty_doctor: bool, is_supervisor: bool}
     */
    private function flags(array $codes): array
    {
        return [
            'is_duty_doctor' => in_array(MemberRole::DutyDoctor->roleCode(), $codes, true),
            'is_supervisor' => in_array(MemberRole::Supervisor->roleCode(), $codes, true),
        ];
    }
}
