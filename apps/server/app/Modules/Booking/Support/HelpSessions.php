<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Auth\HelpedLogin;
use App\Models\User;
use App\Modules\Accounts\Support\HelpedPeople;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\AssistSession;
use App\Modules\Booking\Models\Booking;
use App\Modules\Doctors\Support\NotSelfRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The one door of everything a health worker does inside a session (plan-WP-24 decisions 23 to 27). It is asked at every request, so a session
 * that has ended opens nothing at the next click, and it lets the Actions of the patient's side know who stands in for whom (HelpedLogin).
 *
 * Inside it a worker sees the bookings that were made with help and are still to come. What the patient booked alone, and what is over, is
 * not there: which doctor somebody sees says something about their health.
 */
final readonly class HelpSessions
{
    private const array STILL_TO_COME = [BookingStatus::PendingPayment, BookingStatus::Confirmed, BookingStatus::Assigned, BookingStatus::InCall];

    public function __construct(private HelpedPeople $helped, private HelpedLogin $standsIn, private NotSelfRule $notSelf) {}

    /** @throws NotFoundHttpException not the worker's own, over, or nobody may be helped by it any more */
    public function open(User $worker, string $sessionId): OpenHelp
    {
        $session = Str::isUuid($sessionId) ? AssistSession::query()->whereKey(strtolower($sessionId))->where('health_worker_user_id', $worker->id)->first() : null;
        $assist = Assist::proven($session ?? throw new NotFoundHttpException);
        $login = $this->helped->loginOf((string) $session->getAttribute('phone_hash'), $assist->personId) ?? throw new NotFoundHttpException;
        $this->standsIn->begin($login->id, $worker->id, $assist->hold(...));

        return new OpenHelp($worker, $assist, $login, $session->expires_at);
    }

    /** The open session of this worker with this patient, or null: for a browser that comes back from the bank without its address. */
    public function idFor(User $worker, string $personId): ?string
    {
        $session = AssistSession::query()->where('health_worker_user_id', $worker->id)->where('person_id', $personId)->where('status', 'open')->orderByDesc('id')->first();
        try {
            return $session === null ? null : Assist::proven($session)->sessionId;
        } catch (NotFoundHttpException) {
            return null;
        }
    }

    /** @return Builder<Booking> */
    public function bookings(OpenHelp $help): Builder
    {
        return Booking::query()->where('person_id', $help->personId())->whereNotNull('assisted_by_user_id')
            ->whereIn('status', array_map(static fn (BookingStatus $one): string => $one->value, self::STILL_TO_COME));
    }

    /** @throws NotFoundHttpException not of this patient, made without help, over, or the worker is its doctor */
    public function booking(OpenHelp $help, string $bookingId): Booking
    {
        $booking = Str::isUuid($bookingId) ? $this->bookings($help)->whereKey(strtolower($bookingId))->first() : null;
        if ($booking === null || ($booking->doctor_id !== null && $this->notSelf->isSelf($help->worker, $booking->doctor_id))) {
            throw new NotFoundHttpException;
        }

        return $booking;
    }

    /** Was this booking of the patient made with help, however it ended? For the payment that was on its way meanwhile. */
    public function hasHelped(OpenHelp $help, string $bookingId): bool
    {
        return Booking::query()->whereKey($bookingId)->where('person_id', $help->personId())->whereNotNull('assisted_by_user_id')->exists();
    }
}
