<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\DoctorOut;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\DoctorsMove;
use Illuminate\Support\Facades\DB;

/**
 * "Fits me": the patient has read the time that the doctor chose (plan-WP-19 decision 18, Default 2). From now on it is their time like
 * every other: whoever does not come then is a no-show by the usual rule. The money back until the start stays as it was.
 */
final class AgreeToNewTime
{
    public function __construct(
        private readonly PersonGuard $guard,
        private readonly StillSignedIn $signedIn,
        private readonly BookingAccess $access,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @throws BookingProblem not_open_any_more (409): the time has begun, or it is not the doctor's choice any more */
    public function handle(User $user, string $personId, string $bookingId): Booking
    {
        return DB::transaction(function () use ($user, $personId, $bookingId): Booking {
            $this->guard->hold($personId);
            $this->access->side($user, $personId);
            $this->signedIn->assert($user->id);
            $booking = Booking::query()->whereKey($this->access->find($user, $personId, $bookingId)->id)->lockForUpdate()->firstOrFail();
            $move = DoctorsMove::last($booking->moves()->get()->all());
            $now = $this->clock->now();
            if ($booking->status !== BookingStatus::Confirmed->value || $booking->scheduled_start === null
                || $now->greaterThanOrEqualTo($booking->scheduled_start) || $move?->cause !== DoctorsMove::MOVED) {
                throw new BookingProblem('not_open_any_more');
            }
            if ($move->agreed_at === null) {
                $move->forceFill(['agreed_at' => $now])->save();
                $this->audit->audit('booking.new_time_agreed', $booking, [], ['move_id' => $move->id, 'agreed_at' => $now]);
            }

            return $booking;
        }, 3);
    }
}
