<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\CaregiverAgreement;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\PrivacyFilter;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Support\ConsultFacts;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Who may do what with a booking (plan-WP-12 decisions 2, 5 and 6): the one class that decides, asked by every Action and by
 * BookingPolicy. Every no is a 404 with the same body as an id that does not exist.
 *
 * - the patient's side (side()): the person, a manager of the family for a dependant, a caregiver with the scope `bookings`;
 * - the form and the recording (opensForm()): the same side, but a caregiver only when the text of their link named them; an older
 *   link books, moves and pays, and is told why the form is closed (plan-WP-08 decision 48 as corrected on 25 Dec 2026);
 * - a reader (reader()) may also be somebody the bookings were only shared with: they read the booking and never write, and
 *   they never see the form, the voice note or the ticked signs;
 * - a consult the person hid from a viewer (plan-WP-08 decision 18) does not exist for them: not in a list, and its page, form,
 *   recording and every write are the 404 of an unknown id, also for the caregiver who booked it;
 * - a health worker with an open session (PersonBasis::Assisted) is none of these: nothing here opens to them by itself;
 * - a reader sees only what was confirmed at least once, never a time that was held and not paid;
 * - the doctor of the booking, only while approved (Doctors\Support\ApprovedDoctor, asked by BookingPolicy::readAsDoctor() and the
 *   list) and only in the states of doctorMayRead(), asked again at every read, also behind a signed link.
 */
final class BookingAccess
{
    public function __construct(
        private readonly PersonGuard $guard,
        private readonly PersonAccess $people,
        private readonly PrivacyFilter $hidden,
        private readonly CaregiverAgreement $agreement,
        private readonly ConsultFacts $consults,
        private readonly ConsentHolds $consentHolds,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /** May this viewer read the bookings of the person? The basis, or 404. */
    public function reader(User $viewer, string $personId): PersonBasis
    {
        return $this->guard->authorize($viewer, $personId, Scope::Bookings);
    }

    /** Does this login act for the person: book, move, cancel, fill in? The basis, or 404. Never by a share. */
    public function side(User $viewer, string $personId): PersonBasis
    {
        $basis = $this->reader($viewer, $personId);

        return $basis === PersonBasis::Shared ? throw new NotFoundHttpException : $basis;
    }

    /** The question of side() as yes or no: a plain read that binds the request to nobody, for a list or a notice. */
    public function isSide(User $viewer, string $personId): bool
    {
        return in_array($this->people->basis($viewer, $personId, Scope::Bookings), [PersonBasis::Own, PersonBasis::FamilyManager, PersonBasis::Caregiver], true);
    }

    /** May this viewer read and fill in the form of the person, hear and make the recording? A plain read, for a page or a list. */
    public function opensForm(User $viewer, string $personId): bool
    {
        return match ($this->people->basis($viewer, $personId, Scope::Bookings)) {
            PersonBasis::Own, PersonBasis::FamilyManager => true,
            PersonBasis::Caregiver => $this->agreement->covers($viewer->id, $personId, CaregiverAgreement::CONSULT_FORM),
            default => false,
        };
    }

    /**
     * The question of side() for every route of the form and the recording. Somebody who has no side gets the 404 of side(); a
     * caregiver with an older agreement sees the booking anyway, so they hear why and what to do.
     *
     * @throws BookingProblem form_not_agreed (409)
     */
    public function formSide(User $viewer, string $personId): PersonBasis
    {
        $basis = $this->side($viewer, $personId);

        return $this->opensForm($viewer, $personId) ? $basis : throw new BookingProblem('form_not_agreed');
    }

    /** A booking is read through its person: the id of somebody else's booking is not found, and neither is a hidden one. */
    public function find(User $viewer, string $personId, string $bookingId): Booking
    {
        $booking = Str::isUuid($bookingId) ? Booking::query()->whereKey($bookingId)->where('person_id', $personId)->first() : null;

        return $booking !== null && $this->sees($viewer, $booking) ? $booking : throw new NotFoundHttpException;
    }

    /** One booking: does this viewer, who may read the bookings of the person, see this one too? */
    public function sees(User $viewer, Booking $booking): bool
    {
        $basis = $this->people->basis($viewer, $booking->person_id, Scope::Bookings);

        return $basis !== null && $basis !== PersonBasis::Assisted && ! $this->isHiddenFrom($viewer, $booking)
            && ($basis !== PersonBasis::Shared || self::onceConfirmed(Booking::query()->whereKey($booking->id))->exists());
    }

    /**
     * The bookings of a person as this viewer may see them, for a list. The controller has asked reader() before.
     *
     * @return Builder<Booking>
     */
    public function visible(User $viewer, string $personId): Builder
    {
        $bookings = Booking::query()->where('person_id', $personId);
        $hidden = $this->consults->bookingIdsOf($this->hidden->hiddenIds($viewer, $personId, HiddenItemType::Consult->value));

        $basis = $this->people->basis($viewer, $personId, Scope::Bookings);

        return ($basis === PersonBasis::Shared ? self::onceConfirmed($bookings) : $bookings)
            ->when($basis === PersonBasis::Assisted, fn (Builder $query): Builder => $query->whereRaw('false'))
            ->when($hidden !== [], fn (Builder $query): Builder => $query->whereNotIn('id', $hidden));
    }

    public function isHiddenFrom(User $viewer, Booking $booking): bool
    {
        $consult = $this->consults->of($booking->id);

        return $consult !== null && $this->hidden->hides($viewer, $booking->person_id, HiddenItemType::Consult->value, $consult['id']);
    }

    /** The same question from the side of the consult, for a module that has no booking in its hands (plan-WP-17). */
    public function isConsultHiddenFrom(User $viewer, string $personId, string $consultId): bool
    {
        return $this->hidden->hides($viewer, $personId, HiddenItemType::Consult->value, $consultId);
    }

    /**
     * isHiddenFrom() for many at once, for each entry of the list its answer (the reminders of one minute).
     *
     * @param  list<array{0: User, 1: Booking}>  $asked
     * @return list<bool>
     */
    public function areHiddenFrom(array $asked): array
    {
        $consults = $this->consults->ofMany(array_values(array_unique(array_map(fn (array $one): string => $one[1]->id, $asked))));
        $with = array_filter($asked, fn (array $one): bool => isset($consults[$one[1]->id]));
        $hidden = array_combine(array_keys($with), $this->hidden->hidesMany(
            array_map(fn (array $one): array => [$one[0], $one[1]->person_id, $consults[$one[1]->id]['id']], array_values($with)), HiddenItemType::Consult->value));

        return array_map(fn (int $place): bool => $hidden[$place] ?? false, array_keys($asked));
    }

    /**
     * The upazila where the person lives, for the hospitals of the emergency page (decision 9): the side sees it, but a caregiver
     * only with the scope `act_for` (plan-WP-08 decision 48). Null: 999 and the helplines, and the picker stands open.
     */
    public function homeArea(User $viewer, string $personId): ?string
    {
        $scope = $this->people->basis($viewer, $personId, Scope::Bookings) === PersonBasis::Caregiver ? Scope::ActFor : Scope::Bookings;
        if (! in_array($this->people->basis($viewer, $personId, $scope), [PersonBasis::Own, PersonBasis::FamilyManager, PersonBasis::Caregiver], true)) {
            return null;
        }
        $id = DB::table('persons')->where('id', $personId)->value('upazila_id');

        return is_string($id) ? $id : null;
    }

    /** The app names the booking alone: its person is found, then asked for. A no and an unknown id are the same 404. */
    public function openAsReader(User $viewer, string $bookingId): Booking
    {
        $booking = $this->byId($bookingId);
        $this->reader($viewer, $booking->person_id);

        return $this->find($viewer, $booking->person_id, $booking->id);
    }

    /** The same for a write: never by a share. */
    public function openAsSide(User $viewer, string $bookingId): Booking
    {
        $booking = $this->byId($bookingId);
        $this->side($viewer, $booking->person_id);

        return $this->find($viewer, $booking->person_id, $booking->id);
    }

    /** The same for the form and the recording. A booking that is hidden or unknown is the 404 first. */
    public function openAsFormSide(User $viewer, string $bookingId): Booking
    {
        $booking = $this->openAsSide($viewer, $bookingId);
        $this->formSide($viewer, $booking->person_id);

        return $booking;
    }

    /** The same for a payment: a caregiver needs the scope `payments` as well. */
    public function openAsPayer(User $viewer, string $bookingId): Booking
    {
        $booking = $this->openAsSide($viewer, $bookingId);
        if ($this->guard->authorize($viewer, $booking->person_id, Scope::Payments) === PersonBasis::Shared) {
            throw new NotFoundHttpException;
        }

        return $booking;
    }

    /** The viewer's own person: what the app means when it names nobody. */
    public function ownPersonId(User $viewer): string
    {
        $id = DB::table('persons')->where('user_id', $viewer->id)->value('id');

        return is_string($id) ? $id : throw new NotFoundHttpException;
    }

    /**
     * What was confirmed at least once; an instant consult never is, it stood in the line. Only a booking that ended without a
     * consult needs its history read.
     *
     * @param  Builder<Booking>  $bookings
     * @return Builder<Booking>
     */
    private static function onceConfirmed(Builder $bookings): Builder
    {
        return $bookings->where(fn (Builder $either) => $either->whereNotIn('bookings.status', ['pending_payment', 'expired', 'cancelled'])
            ->orWhereExists(fn ($step) => $step->selectRaw('1')->from('booking_status_history as step')
                ->whereColumn('step.booking_id', 'bookings.id')->whereIn('step.to_status', [BookingStatus::Confirmed->value, BookingStatus::InQueue->value])));
    }

    private function byId(string $bookingId): Booking
    {
        return (Str::isUuid($bookingId) ? Booking::query()->find($bookingId) : null) ?? throw new NotFoundHttpException;
    }

    /**
     * Does this doctor read the booking, its form and its voice note now (decision 6, RL-01, RL-07)? Yes while the consult is to
     * come or runs, and after it until `access.consult_window_days` after it was closed. One that nobody closed counts from its
     * start, whatever its state says; only a call that runs has no end. No for an unpaid or expired one, and no from the moment
     * it is cancelled, missed, back in the line or given to another doctor: a patient who cancels because this doctor should not
     * know is obeyed at once.
     */
    public function doctorMayRead(string $doctorId, Booking $booking): bool
    {
        // Given to this doctor by another one, and the patient has not said yes to them: they see that somebody comes, and read nothing
        // (plan-WP-19 decision 16).
        return $this->isWorkOf($doctorId, $booking) && $this->consentHolds->for($booking);
    }

    /** The question of doctorMayRead() without the yes of the patient to this doctor. */
    private function isWorkOf(string $doctorId, Booking $booking): bool
    {
        return $booking->doctor_id === $doctorId && match (BookingStatus::from($booking->status)) {
            BookingStatus::InCall => true,
            BookingStatus::Confirmed, BookingStatus::Assigned => $this->insideWindow($booking->scheduled_start ?? $booking->created_at),
            BookingStatus::Completed => $this->insideWindow($this->consults->of($booking->id)['closedAt'] ?? $booking->scheduled_start ?? $booking->created_at),
            default => false,
        };
    }

    /**
     * Has this doctor a consult with this person that opens the record now (RL-01 a)? The same rule for every booking of the two, the
     * newest first. After a pass the new doctor waits for the consent like everybody else (ConsentHolds).
     */
    public function doctorReadsPerson(string $doctorId, string $personId): bool
    {
        return Booking::query()->where('person_id', $personId)->where('doctor_id', $doctorId)
            ->whereIn('status', [BookingStatus::InCall->value, BookingStatus::Confirmed->value, BookingStatus::Assigned->value, BookingStatus::Completed->value])
            ->orderByDesc('created_at')->orderByDesc('id')->get()
            ->contains(fn (Booking $booking): bool => $this->doctorMayRead($doctorId, $booking));
    }

    /** Is this consult the work of this doctor now? By the id of the booking, for a module that holds only that. */
    public function doctorServesId(string $doctorId, string $bookingId): bool
    {
        $booking = Booking::query()->find($bookingId);

        return $booking !== null && $this->doctorMayRead($doctorId, $booking);
    }

    /** Is the consult of this booking this doctor's now, with or without the consent that is asked anew after a pass? Enough for the call. */
    public function isTheirs(string $doctorId, string $bookingId): bool
    {
        $booking = Booking::query()->find($bookingId);

        return $booking !== null && $this->isWorkOf($doctorId, $booking);
    }

    /** A start that is still to come passes too. */
    private function insideWindow(CarbonImmutable $from): bool
    {
        return $this->clock->now()->lessThanOrEqualTo($from->addDays($this->settings->int('access.consult_window_days')));
    }
}
