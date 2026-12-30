<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\RuleSets\RuleSetKind;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Actions\Booking\ConfirmBooking;
use App\Modules\Booking\Actions\Queue\AcceptOffer;
use App\Modules\Booking\Actions\Queue\RunQueue;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\DangerSignCheck;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Booking\Support\PaidBy;
use App\Modules\Booking\Support\RuleSnapshot;
use App\Modules\Calls\Actions\OpenConsult;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\Speciality;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * "A doctor now" for tests (plan-WP-12b): a shift that runs, doctors who are switched on, patients who paid. The clock starts on Friday
 * 15 January 2027, 12:00 in Dhaka; the shift runs from 11:00 to 17:00. Patients come into the line through ConfirmBooking, as in life.
 */
final class QueueFixtures
{
    public const int FEE = 300;

    /** The clock, the texts and the kinds of notice; no shift yet. */
    public static function boot(): TestClock
    {
        $clock = RosterFixtures::boot();
        (new NotificationTemplateSeeder)->run();
        self::gp();

        return $clock;
    }

    /** The speciality "a doctor now" is sold for. */
    public static function gp(): string
    {
        $id = DB::table('specialities')->where('is_active', true)->where('is_gp', true)->orderBy('sort')->orderBy('id')->value('id');

        return is_string($id) ? $id : Speciality::factory()->create(['is_gp' => true, 'is_active' => true, 'sort' => 1])->id;
    }

    /** This login ticked a danger sign for this person, just now. */
    public static function ticked(User $user, string $personId): string
    {
        return DangerSignCheck::factory()->create([
            'person_id' => $personId, 'checked_by_user_id' => $user->id, 'rule_set_id' => RuleSetFixtures::currentActiveSet(RuleSetKind::DangerSigns),
            'outcome' => 'emergency_shown', 'emergency_shown_at' => now(), 'created_at' => now(),
        ])->id;
    }

    /** What "a doctor now" costs; without it nothing is sold. @param array<string, mixed> $values */
    public static function price(int $taka = self::FEE, string $mode = 'video', array $values = []): string
    {
        return CalendarFixtures::fee(self::gp(), $mode, ['booking_kind' => 'instant', 'fee_taka' => $taka, ...$values]);
    }

    /** The price ends at this moment, and this one takes its place; null: nothing does. A price that has begun is never deleted. */
    public static function newPrice(?int $taka, string $mode = 'video'): void
    {
        DB::table('fee_schedules')->where('booking_kind', 'instant')->update(['valid_to' => now()]);
        if ($taka !== null) {
            self::price($taka, $mode, ['valid_from' => now()]);
        }
    }

    /** A running shift with these doctors, every one switched on. */
    public static function shift(Doctor ...$duty): DutyShift
    {
        $shift = RosterFixtures::live(RosterFixtures::doctor(['SUP'], 'Shift Leader'), array_values($duty), '2027-01-15 11:00', '2027-01-15 17:00');
        self::seats($shift, 'available');

        return $shift;
    }

    public static function seats(DutyShift $shift, string $availability, ?Doctor $doctor = null): void
    {
        DB::table('duty_shift_members')->where('duty_shift_id', $shift->id)->where('role', 'duty_doctor')
            ->when($doctor !== null, fn ($query) => $query->where('doctor_id', $doctor?->id))->update(['availability' => $availability]);
    }

    public static function seat(DutyShift $shift, Doctor $doctor): string
    {
        return (string) DB::table('duty_shift_members')->where('duty_shift_id', $shift->id)->where('doctor_id', $doctor->id)->value('availability');
    }

    /** An instant consult that waits for its payment. @param  array<string, mixed>  $values */
    public static function unpaid(User $booker, Person $person, array $values = []): Booking
    {
        $gp = self::gp();
        $booking = Booking::factory()->instant()->create([
            'person_id' => $person->id, 'booked_by_user_id' => $booker->id, 'status' => 'pending_payment', 'pay_by' => now()->addMinutes(10), 'speciality_id' => $gp,
            'fee_taka' => self::FEE, 'platform_fee_bp' => 2000, 'rules' => RuleSnapshot::now(app(SettingsService::class), $gp)->toArray(), ...$values,
        ]);
        app(OpenConsult::class)->handle($booking->id, $person->id, null, $gp, 'instant', 'video', 'first');

        return $booking;
    }

    /**
     * A new patient who paid and stands in the line.
     *
     * @param  array<string, mixed>  $values
     */
    public static function inLine(bool $isUrgent = false, array $values = []): Booking
    {
        [$user, $person] = BookingFixtures::patient();
        if ($isUrgent) {
            $values['danger_check_id'] = DangerSignCheck::factory()->create(['person_id' => $person->id, 'checked_by_user_id' => $user->id, 'outcome' => 'emergency_shown', 'created_at' => now()])->id;
        }

        return self::paid(self::unpaid($user, $person, $values));
    }

    public static function paid(Booking $booking): Booking
    {
        app(ConfirmBooking::class)->handle($booking->id, PaidBy::free());

        return $booking->refresh();
    }

    /** One look at the line. */
    public static function tick(): void
    {
        app()->forgetScopedInstances();
        app(RunQueue::class)->handle();
    }

    public static function entry(Booking $booking): QueueEntry
    {
        return QueueEntry::query()->where('booking_id', $booking->id)->sole();
    }

    /** The patient has the offer of this doctor, who says yes. */
    public static function taken(Booking $booking, Doctor $doctor): Booking
    {
        $entry = self::entry($booking);
        if ($entry->offered_doctor_id !== $doctor->id) {
            throw new RuntimeException("the patient is not offered to this doctor: {$entry->status}");
        }

        return app(AcceptOffer::class)->handle(self::login($doctor), $entry->id);
    }

    public static function login(Doctor $doctor): User
    {
        return RosterFixtures::login($doctor);
    }

    /** @return array{0: string, 1: string, 2: string|null, 3: string} booking, entry, refund reason with its share, consult */
    public static function state(Booking $booking): array
    {
        $row = DB::table('bookings as b')->join('consults as c', 'c.booking_id', '=', 'b.id')->leftJoin('queue_entries as q', 'q.booking_id', '=', 'b.id')
            ->where('b.id', $booking->id)->first(['b.status', 'q.status as entry', 'b.refund_reason', 'b.refund_bp', 'c.status as consult']);

        return [$row->status, $row->entry ?? 'none', $row->refund_reason === null ? null : "{$row->refund_reason} {$row->refund_bp}", $row->consult];
    }

    /** How many notices of this key exist. */
    public static function told(string $key): int
    {
        return DB::table('notifications')->where('template_key', $key)->count();
    }
}
