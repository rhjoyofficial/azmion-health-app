<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Http\ETag;
use App\Core\Ids\SystemActor;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorConsentRecord;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Support\DoctorConsentStatus;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Foundation\Models\UserTwoFactor;
use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Doctors and shifts of the duty roster tests (plan-WP-11 group E1). Rows are written raw, never by the Action under test.
 * Times are Dhaka wall clock, as in CalendarFixtures. The clock starts on Friday 15 January 2027, 12:00 in Dhaka.
 */
final class RosterFixtures
{
    /** The four notices of the roster; their real words are seeded by NotificationTemplateSeeder. */
    public const array NOTICES = ['doctor.shift_published', 'doctor.shift_changed', 'doctor.shift_cancelled', 'doctor.duty_roles_changed'];

    public static function boot(): TestClock
    {
        $clock = AccessFixtures::boot();
        foreach (self::NOTICES as $key) {
            foreach (['bn', 'en'] as $locale) {
                if (! NotificationTemplate::query()->where(['key' => $key, 'channel' => 'in_app', 'locale' => $locale])->exists()) {
                    NotificationTemplate::query()->create([
                        'key' => $key, 'channel' => 'in_app', 'locale' => $locale, 'version' => 1, 'status' => 'published',
                        'title' => 'Duty', 'body' => str_contains($key, 'roles') ? '{{date}}' : '{{date}} {{from}} {{to}}', 'edited_by' => NotificationTemplate::SEEDED_BY,
                    ]);
                }
            }
        }

        return $clock;
    }

    /**
     * An approved doctor who has these roles and agreed to the onboarding text.
     *
     * @param  list<string>  $roles
     */
    public static function doctor(array $roles = ['DUT'], string $name = 'Test Doctor', string $validUntil = '2030-12-31'): Doctor
    {
        $doctorId = CalendarFixtures::doctor($validUntil);
        $userId = (string) DB::table('doctors')->where('id', $doctorId)->value('user_id');
        DB::table('doctors')->where('id', $doctorId)->update(['title' => 'Dr.', 'full_name' => $name]);
        UserTwoFactor::factory()->create(['user_id' => $userId, 'method' => 'pin', 'secret_enc' => null, 'enabled' => true]);
        foreach (['DOC', ...$roles] as $code) {
            UserRole::factory()->code($code)->create(['user_id' => $userId]);
        }
        self::consent($doctorId);

        return Doctor::query()->findOrFail($doctorId);
    }

    /** This doctor has agreed to the newest text of the onboarding: without that nobody comes into a call. */
    public static function consent(string $doctorId): void
    {
        if (app(DoctorConsentStatus::class)->currentVersion() === null) {
            ConsentDocument::factory()->published()->create(['key' => DoctorConsentStatus::DOCUMENT_KEY, 'audience' => 'doctor']);
        }
        DoctorConsentRecord::factory()->create(['doctor_id' => $doctorId]);
    }

    public static function login(Doctor $doctor): User
    {
        return User::query()->findOrFail($doctor->user_id);
    }

    /**
     * @param  list<Doctor>  $duty
     * @param  array<string, mixed>  $values
     */
    public static function draft(?Doctor $supervisor, array $duty, string $from = '2027-01-17 08:00', string $to = '2027-01-17 12:00', array $values = []): DutyShift
    {
        $id = (string) DB::table('duty_shifts')->insertGetId([
            'kind' => 'instant_gp', 'starts_at' => CalendarFixtures::at($from), 'ends_at' => CalendarFixtures::at($to),
            'rate_setting_key' => 'shifts.rate.instant_gp_hour_taka', 'status' => 'planned', 'created_by' => SystemActor::ID, ...$values,
        ]);
        foreach ($duty as $doctor) {
            CalendarFixtures::seat($id, $doctor->id);
        }
        if ($supervisor !== null) {
            CalendarFixtures::seat($id, $supervisor->id, 'supervisor');
        }

        return DutyShift::query()->findOrFail($id);
    }

    /**
     * A shift the doctors see.
     *
     * @param  list<Doctor>  $duty
     * @param  array<string, mixed>  $values
     */
    public static function live(Doctor $supervisor, array $duty, string $from = '2027-01-17 08:00', string $to = '2027-01-17 12:00', array $values = []): DutyShift
    {
        $shift = self::draft($supervisor, $duty, $from, $to, $values);
        CalendarFixtures::publish($shift->id);

        return $shift->refresh();
    }

    public static function seat(DutyShift $shift, Doctor $doctor): ?DutyShiftMember
    {
        return DutyShiftMember::query()->where('duty_shift_id', $shift->id)->where('doctor_id', $doctor->id)->first();
    }

    public static function version(DutyShift $shift): string
    {
        return (string) ETag::of('duty_shifts', $shift->id);
    }

    /** What an Action refused with, and what it told beside the code. @return array{string, int, array<string, mixed>} */
    public static function refused(Closure $call): array
    {
        try {
            $call();
        } catch (DoctorProblem $e) {
            return [$e->problem, $e->status, $e->facts];
        }

        throw new RuntimeException('nothing was refused');
    }

    public static function notices(Doctor $doctor, string $key): int
    {
        return AccessFixtures::notices(self::login($doctor), $key);
    }
}
