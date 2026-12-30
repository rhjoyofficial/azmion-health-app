<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Modules\Booking\Actions\DoctorOut\ActForDoctor;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\DoctorOutOrder;
use App\Modules\DoctorPortal\Support\Intervention;
use App\Modules\Foundation\Models\UserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** A paid consult at 09:00 on 18 January 2027 and other doctors of the same field who are free then (WP-19b). */
final class DoctorOutFixtures
{
    public const string AT = '2027-01-18 09:00';

    public const string REASON = 'My child has a high fever';

    /** The login of a doctor made by CalendarFixtures, with the role. */
    /** One human with two logins: the doctor is also this patient. The phone number tells it. */
    public static function isAlso(string $doctorId, User $patient): void
    {
        $set = DB::update('UPDATE users SET phone_hash = p.phone_hash, phone_enc = p.phone_enc FROM users p
            WHERE p.id = ? AND p.phone_hash IS NOT NULL AND users.id = (SELECT user_id FROM doctors WHERE id = ?)', [$patient->id, $doctorId]);
        $set === 1 || throw new LogicException('the patient has no number to share');
    }

    public static function login(string $doctorId, string $role = 'DOC'): User
    {
        $user = User::query()->findOrFail(DB::table('doctors')->where('id', $doctorId)->value('user_id'));
        if (DB::table('user_roles')->where('user_id', $user->id)->doesntExist()) {
            UserRole::factory()->code($role)->create(['user_id' => $user->id]);
        }

        return $user;
    }

    /** Another doctor of the same field, who is free at the same time and takes so much. */
    public static function colleague(string $likeDoctorId, int $taka, string $at = self::AT): string
    {
        $speciality = CalendarFixtures::primary($likeDoctorId);
        $doctorId = CalendarFixtures::doctor(priced: false);
        DB::table('doctor_specialities')->where('doctor_id', $doctorId)->update(['speciality_id' => $speciality]);
        CalendarFixtures::fee($speciality, 'video', ['doctor_id' => $doctorId, 'fee_taka' => $taka]);
        self::works($doctorId);
        BookingFixtures::slot($doctorId, $at);

        return $doctorId;
    }

    /** Every day from 08:00 to 12:00: a leave asks the plan again, and a time that is in no plan goes. */
    public static function works(string $doctorId): void
    {
        CalendarFixtures::everyDay($doctorId, '08:00', '12:00');
    }

    /** A free time of this doctor: the one that the plan has made meanwhile, or a new one. */
    public static function time(string $doctorId, string $at): string
    {
        return CalendarFixtures::slotAt($doctorId, $at) ?: BookingFixtures::slot($doctorId, $at);
    }

    public static function slotOf(string $doctorId, string $at = self::AT): string
    {
        return CalendarFixtures::slotAt($doctorId, $at);
    }

    public static function cancel(User $by, Booking $booking, ?string $key = null, ?string $version = null): Intervention
    {
        return self::act($by, $booking, DoctorOutOrder::cancel(self::REASON, $key ?? (string) Str::uuid7(), $version ?? MyBookingFixtures::version($booking->id)));
    }

    public static function pass(User $by, Booking $booking, string $toDoctorId, int $shownTaka, ?string $key = null, ?string $version = null, string $at = self::AT): Intervention
    {
        return self::act($by, $booking, DoctorOutOrder::pass(self::slotOf($toDoctorId, $at), $shownTaka, self::REASON, $key ?? (string) Str::uuid7(), $version ?? MyBookingFixtures::version($booking->id)));
    }

    public static function reschedule(User $by, Booking $booking, string $slotId, ?string $key = null, ?string $version = null): Intervention
    {
        return self::act($by, $booking, DoctorOutOrder::reschedule($slotId, self::REASON, $key ?? (string) Str::uuid7(), $version ?? MyBookingFixtures::version($booking->id)));
    }

    public static function act(User $by, Booking $booking, DoctorOutOrder $order): Intervention
    {
        app()->forgetScopedInstances();

        return app(ActForDoctor::class)->handle($by, $booking->id, $order);
    }
}
