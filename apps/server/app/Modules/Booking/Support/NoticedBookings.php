<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Models\User;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Accounts\Support\SeenPeople;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Support\ConsultFacts;
use App\Modules\Doctors\Support\ApprovedDoctor;
use Illuminate\Support\Facades\Gate;

/**
 * The bookings that the notices of a login speak of: about which of them may it still read, and which can it open (plan-WP-15
 * decision 16)? BookingAccess stays the judge; this class only asks for a whole page at once.
 *
 * - the patient's side: who has the bookings of the person today, never by a share, and not a consult that was hidden from them;
 * - the doctor: while the booking is theirs. A cancelled one keeps its date and time, for a doctor has to know which hour is free
 *   again; its page is closed to them, so it has no link;
 * - the office: whoever may read the list of bookings.
 */
final class NoticedBookings
{
    public function __construct(
        private readonly BookingAccess $access,
        private readonly SeenPeople $people,
        private readonly ConsultFacts $consults,
    ) {}

    /**
     * @param  array<string, string|null>  $bookings  id of the booking => the person the notice names, null in a notice to a doctor or the office
     * @return array<string, bool> a booking that is missing: nothing of it may be read; true: its page opens too
     */
    public function of(User $reader, array $bookings): array
    {
        return match (true) {
            $bookings === [] => [],
            $reader->account_kind === 'patient' => $this->ofTheSide($reader, array_filter($bookings)),
            $reader->account_kind === 'doctor' => $this->ofTheDoctor($reader, array_keys($bookings)),
            $reader->account_kind === 'staff' && Gate::forUser($reader)->allows('readOffice', Booking::class) => array_fill_keys(
                Booking::query()->whereKey(array_keys($bookings))->pluck('id')->all(), true),
            default => [],
        };
    }

    /**
     * @param  array<string, string>  $bookings
     * @return array<string, bool>
     */
    private function ofTheSide(User $reader, array $bookings): array
    {
        $people = array_values(array_filter(array_unique($bookings), fn (string $personId): bool => $this->access->isSide($reader, $personId)));
        if ($people === []) {
            return [];
        }
        $hidden = $this->consults->bookingIdsOf($this->people->hiddenIds($reader, $people, HiddenItemType::Consult));
        $shown = [];
        foreach (Booking::query()->whereKey(array_keys($bookings))->whereIn('person_id', $people)->whereNotIn('id', $hidden)->pluck('person_id', 'id') as $id => $personId) {
            // The person the notice names, and no other.
            if ($bookings[$id] === $personId) {
                $shown[$id] = true;
            }
        }

        return $shown;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, bool>
     */
    private function ofTheDoctor(User $reader, array $ids): array
    {
        $mayOpen = Gate::forUser($reader)->allows(BookingPermissions::INTAKE_READ);
        $shown = [];
        foreach (Booking::query()->whereKey($ids)->whereIn('doctor_id', ApprovedDoctor::ids($reader))->get() as $booking) {
            // How long a consult that is over stays open is a question of its own for each: such a notice has no link.
            $shown[$booking->id] = $mayOpen && $booking->status !== BookingStatus::Completed->value
                && $this->access->doctorMayRead((string) $booking->doctor_id, $booking);
        }

        return $shown;
    }
}
