<?php

declare(strict_types=1);

namespace App\Modules\Booking\Policies;

use App\Core\Auth\BasePolicy;
use App\Models\User;
use App\Modules\Accounts\Support\BesideThem;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Contracts\OwnMoney;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Booking\Support\DutyPost;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Doctors\Support\RunningSupervisor;
use App\Modules\Foundation\Support\PermissionSet;
use Illuminate\Auth\Access\Response;

/**
 * Whose booking is it (plan-WP-12 decisions 2, 5, 6 and 46)? The keys of spec/03 say what a role may do at all; this class says
 * with which booking. Every no about a booking is a 404. The patient's pages ask the same through BookingAccess, because their
 * address names the person; this policy serves the pages that name only the booking.
 */
final class BookingPolicy extends BasePolicy
{
    /** Operations and finance read the office list (decision 46). Another role gets no, whatever keys it was given. */
    private const array OFFICE = ['OPS', 'FIN'];

    public function __construct(
        private readonly BookingAccess $access,
        private readonly PermissionSet $permissions,
        private readonly RunningSupervisor $shifts,
        private readonly BesideThem $beside,
        private readonly OwnMoney $money,
        private readonly DutyPost $post,
    ) {}

    /** The person's side, or somebody the bookings were shared with. */
    public function view(User $user, Booking $booking): Response
    {
        $may = $this->access->isSide($user, $booking->person_id) || $this->hasShare($user, $booking->person_id, Scope::Bookings->value);

        return $may && $this->access->sees($user, $booking) ? Response::allow() : $this->notFound();
    }

    /** Move, cancel, fill in: the person's side only, never a share. */
    public function change(User $user, Booking $booking): Response
    {
        return $user->can(BookingPermissions::CHANGE) && $this->side($user, $booking) ? Response::allow() : $this->notFound();
    }

    /** The doctor of the booking while approved, in the states of decision 6. Both are asked again at every read. */
    public function readAsDoctor(User $user, Booking $booking): Response
    {
        $doctorId = ApprovedDoctor::idOf($user);

        return $user->can(BookingPermissions::INTAKE_READ) && $doctorId !== null && $this->access->doctorMayRead($doctorId, $booking) ? Response::allow() : $this->notFound();
    }

    /**
     * The doctor cannot come (plan-WP-19 decision 14): the approved doctor of the booking; for them the supervisor of a shift that runs now,
     * or the office, but never for a booking of their own side. Every no is the 404 of an unknown id, also for the former doctor one second
     * after the pass.
     */
    public function actForDoctor(User $user, Booking $booking): Response
    {
        if (! $user->can(BookingPermissions::DOCTOR_OUT)) {
            return $this->notFound();
        }
        $doctorId = ApprovedDoctor::idOf($user);
        if ($doctorId !== null && $doctorId === $booking->doctor_id) {
            return Response::allow();
        }
        $helps = $doctorId !== null ? $this->shifts->is($doctorId) : $this->holds($user, ['OPS']);

        return $helps && ! $this->isBeside($user, $booking) ? Response::allow() : $this->notFound();
    }

    /**
     * The form and the voice note, with a written reason (plan-WP-19 decision 20): the supervisor of the shift that runs now, for somebody
     * who is still in its line or with one of its doctors, never for their own side. ReadFormWithReason asks for the reason.
     */
    public function readFormOfShift(User $user, Booking $booking): Response
    {
        $doctorId = $user->can(BookingPermissions::INTAKE_READ) && $user->can(BookingPermissions::QUEUE_ASSIGN) ? ApprovedDoctor::idOf($user) : null;
        $seat = $doctorId === null ? null : $this->post->of($doctorId);

        return $seat !== null && $seat['isSupervisor'] && DutyPost::isOfShift($booking->id, $seat['shiftId']) && ! $this->isBeside($user, $booking)
            ? Response::allow() : $this->notFound();
    }

    /** The same for the medical lead: any booking but one of their own side. */
    public function readFormAsLead(User $user, Booking $booking): Response
    {
        return $user->can(BookingPermissions::INTAKE_READ) && $this->holds($user, ['ML']) && ! $this->isBeside($user, $booking) ? Response::allow() : $this->notFound();
    }

    /** The same rule as for the doctor who gets a patient: whoever booked or paid, the patient, and everybody beside them. */
    private function isBeside(User $user, Booking $booking): bool
    {
        return $this->beside->among([$user->id], array_values(array_unique([$booking->booked_by_user_id, ...$this->money->payersOf($booking->id)])), $booking->person_id) !== [];
    }

    /** The office list and one booking of it. */
    public function readOffice(User $user): Response
    {
        return $user->can(BookingPermissions::READ_OFFICE) && $this->holds($user, self::OFFICE) ? Response::allow() : Response::deny();
    }

    /** The office cancels, or writes down that it called the patient. */
    public function changeAsOffice(User $user, Booking $booking): Response
    {
        return $user->can(BookingPermissions::READ_OFFICE) && $user->can(BookingPermissions::CHANGE) && $this->holds($user, ['OPS']) ? Response::allow() : Response::deny();
    }

    /** @param  list<string>  $roles */
    private function holds(User $user, array $roles): bool
    {
        return array_intersect($roles, $this->permissions->rolesFor($user)) !== [];
    }

    private function side(User $user, Booking $booking): bool
    {
        return $this->access->isSide($user, $booking->person_id) && $this->access->sees($user, $booking);
    }
}
