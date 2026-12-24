<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Crypto\BlindIndex;
use App\Models\User;
use App\Modules\Doctors\Actions\Review\ChangeDoctorPhone;
use App\Modules\Doctors\Actions\Review\ResetDoctorSecondStep;
use App\Modules\Doctors\Enums\RecoveryStep;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\RecoveryPairRule;
use Illuminate\Support\Facades\DB;

/** A doctor who lost the SIM or the PIN, and the two things an admin can do about it (plan-WP-11 decision 50). */
final class RecoveryFixtures
{
    public const string OLD = '+8801711111111';

    public const string NEW = '+8801922222222';

    /**
     * A doctor who works here and signs in with the number OLD.
     *
     * @param  array<string, mixed>  $values
     */
    public static function doctor(array $values = []): Doctor
    {
        $doctor = ReviewFixtures::doctor(values: $values);
        self::number($doctor->user, self::OLD);

        return $doctor->refresh();
    }

    public static function number(User $user, string $e164): void
    {
        $user->forceFill(['phone_enc' => $e164, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $e164)])->save();
    }

    /** $by signs in with a fresh step-up and changes the number. True: it was the paired case. */
    public static function change(User $by, Doctor $doctor, string $phone = '01922-222222', ?string $version = null, string $reason = 'Lost SIM, called back'): bool
    {
        AccessFixtures::signIn($by);

        return app(ChangeDoctorPhone::class)->handle($by, $doctor->id, $phone, $reason, $version ?? self::version($doctor, RecoveryStep::Phone));
    }

    /** $by signs in with a fresh step-up and resets the PIN. True: it was the paired case. */
    public static function reset(User $by, Doctor $doctor, ?string $version = null, string $reason = 'Forgot the PIN, called back'): bool
    {
        AccessFixtures::signIn($by);

        return app(ResetDoctorSecondStep::class)->handle($by, $doctor->id, $reason, $version ?? self::version($doctor, RecoveryStep::SecondStep));
    }

    /** What the page would send back for this step now. */
    public static function version(Doctor $doctor, RecoveryStep $step): string
    {
        return RecoveryPairRule::version($doctor->id, $step);
    }

    /** The PIN and the whole row of the second step as they are stored, so any change of a byte shows. */
    public static function factors(Doctor $doctor): string
    {
        return (string) DB::scalar("SELECT coalesce(u.pin_hash, '-') || '|' || (SELECT t::text FROM user_two_factor t WHERE t.user_id = u.id) FROM users u WHERE u.id = ?", [$doctor->user_id]);
    }

    /** @return array{string|null, string|null, string|null, string|null} number changed at and by, second step reset at and by */
    public static function marks(Doctor $doctor): array
    {
        $row = DB::table('doctors')->where('id', $doctor->id)
            ->first(['phone_changed_at', 'phone_changed_by', 'second_step_reset_at', 'second_step_reset_by']);

        return [$row->phone_changed_at, $row->phone_changed_by, $row->second_step_reset_at, $row->second_step_reset_by];
    }
}
