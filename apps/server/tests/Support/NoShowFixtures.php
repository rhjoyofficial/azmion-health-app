<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Modules\Booking\Actions\NoShow\CheckNoShows;
use App\Modules\Booking\Actions\NoShow\OverrideNoShow;
use App\Modules\Booking\Contracts\CallPresence;
use App\Modules\Booking\Contracts\Presence;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\NoShowRecord;
use Closure;
use Illuminate\Support\Facades\DB;

/** The no-show for tests (plan-WP-12 decisions 41 and 42): who was in the call is said by the test, as WP-16 will say it. */
final class NoShowFixtures
{
    public const string REASON = 'The doctor told us that the patient was there.';

    /** @param  Presence|Closure(string): Presence  $answer */
    public static function presence(Presence|Closure $answer): void
    {
        app()->instance(CallPresence::class, new class($answer) implements CallPresence
        {
            /** @param  Presence|Closure(string): Presence  $answer */
            public function __construct(private readonly Presence|Closure $answer) {}

            public function of(string $bookingId): Presence
            {
                return $this->answer instanceof Closure ? ($this->answer)($bookingId) : $this->answer;
            }
        });
    }

    /** One look, as the job does it. */
    public static function check(): void
    {
        app()->forgetScopedInstances();
        app(CheckNoShows::class)->handle();
    }

    public static function overrule(User $staff, Booking $booking, string $party, int $refundBp, string $reason = self::REASON): void
    {
        app()->forgetScopedInstances();
        app(OverrideNoShow::class)->handle($staff, $booking->id, $party, $refundBp, $reason);
        app()->forgetScopedInstances();
    }

    /** Other rules than those of today were shown when this one was booked. @param  array<string, int>  $rules */
    public static function rules(Booking $booking, array $rules): void
    {
        DB::update('UPDATE bookings SET rules = rules || ?::jsonb WHERE id = ?', [json_encode((object) $rules, JSON_THROW_ON_ERROR), $booking->id]);
    }

    /** @return array{0: string, 1: string|null} the booking and its debt */
    public static function state(Booking $booking): array
    {
        $row = $booking->refresh();

        return [$row->status, $row->refund_reason === null ? null : "{$row->refund_reason} {$row->refund_bp}"];
    }

    /** A doctor who did not come at this moment; the booking stands at that time too. The time is one of Dhaka. */
    public static function missed(string $doctorId, User $user, string $personId, string $at): NoShowRecord
    {
        $booking = OfficeFixtures::row($personId, $user->id, $doctorId, 'no_show_doctor', $at);

        return NoShowRecord::factory()->create(['booking_id' => $booking->id, 'party' => 'doctor', 'detected_at' => $booking->scheduled_start->addMinutes(5)]);
    }
}
