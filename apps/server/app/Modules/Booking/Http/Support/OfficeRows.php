<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Phone\BdPhone;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\WhoToCall;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Policies\BookingPolicy;
use App\Modules\Booking\Support\CallList;
use App\Modules\Calls\Support\ConsultFacts;
use App\Modules\Doctors\Support\BookedWith;
use Illuminate\Support\Facades\DB;

/**
 * A booking as the office sees it (OfficeBookingRow): no form, no recording, no ticked sign, no speciality. One set of questions for
 * a page of rows. Whoever is shown a number in full is written into the access log HERE, so no page can forget it.
 */
final class OfficeRows
{
    /** The login of the doctor is a matter for the office only this close to the start (plan-WP-12 decision 31). */
    private const int LOCKED_MATTERS_HOURS = 24;

    public function __construct(
        private readonly CallList $calls,
        private readonly WhoToCall $whoToCall,
        private readonly ConsultFacts $consults,
        private readonly BookedWith $with,
        private readonly BookingParts $parts,
        private readonly BookingPolicy $policy,
        private readonly AccessLogger $access,
        private readonly Clock $clock,
    ) {}

    /**
     * One page of the list. A number stands in full only where somebody is to be called.
     *
     * @param  list<Booking>  $bookings
     * @param  array<string, string>  $found  person by booking id: everybody a search found, on this page or behind it
     * @return list<array<string, mixed>> OfficeBookingRow
     */
    public function ofList(User $viewer, array $bookings, array $found): array
    {
        return $this->rows($viewer, $bookings, false, $found);
    }

    /** @return array<string, mixed> OfficeBookingRow of the page of one booking: the number in full, and always a line in the log */
    public function ofPage(User $viewer, Booking $booking): array
    {
        return $this->rows($viewer, [$booking], true, [$booking->id => $booking->person_id])[0];
    }

    /**
     * The name of a member of staff, never a masked phone in its place.
     *
     * @param  list<string|null>  $userIds
     * @return array<string, string>
     */
    public static function staffNames(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter($userIds)));

        return $ids === [] ? [] : DB::table('staff_profiles')->join('users', 'users.id', '=', 'staff_profiles.user_id')->where('users.account_kind', 'staff')
            ->whereIn('staff_profiles.user_id', $ids)->pluck('staff_profiles.display_name', 'staff_profiles.user_id')->all();
    }

    /**
     * @param  list<Booking>  $bookings
     * @param  array<string, string>  $found
     * @return list<array<string, mixed>>
     */
    private function rows(User $viewer, array $bookings, bool $inFull, array $found): array
    {
        $ids = fn (string $column): array => array_values(array_unique(array_filter(array_map(fn (Booking $one): ?string => $one->getAttribute($column), $bookings))));
        $consults = $this->consults->ofMany($ids('id'));
        $asked = [];
        foreach ($bookings as $booking) {
            $asked[$booking->id] = ['person' => $booking->person_id, 'booker' => $booking->booked_by_user_id, 'consult' => $consults[$booking->id]['id'] ?? null];
        }
        $contacts = $this->whoToCall->of($asked);
        $names = DB::table('persons')->whereIn('id', $ids('person_id'))->pluck('display_name', 'id');
        $doctors = $this->with->doctors($ids('doctor_id'));
        $locked = DB::table('doctors')->join('users', 'users.id', '=', 'doctors.user_id')->whereIn('doctors.id', $ids('doctor_id'))->where('users.status', 'locked')->pluck('doctors.id')->flip();
        $changed = DB::table('slots')->whereIn('id', $ids('slot_id'))->where('release_to', '<>', 'open')->pluck('id')->flip();
        $callers = self::staffNames($ids('doctor_out_called_by'));
        $out = $this->calls->out($bookings);
        $bookedBy = $this->parts->bookedByOf($viewer, $bookings);
        $soon = $this->clock->now()->addHours(self::LOCKED_MATTERS_HOURS);

        $rows = [];
        foreach ($bookings as $booking) {
            $toCome = $this->calls->isToCome($booking);
            $isOut = isset($out[$booking->id]);
            $called = $booking->doctor_out_called_at !== null;
            $standsAgain = $toCome && ! $isOut && $called;
            $contact = $contacts[$booking->id] ?? null;
            $whole = $contact !== null && ($inFull || $isOut || $standsAgain);
            if ($whole) {
                $found[$booking->id] = $booking->person_id;
            }
            $doctor = $doctors[$booking->doctor_id] ?? null;
            $callIsDue = $isOut && ! $called && $contact !== null && $this->policy->changeAsOffice($viewer, $booking)->allowed();

            $rows[] = [
                'number' => $booking->number,
                'patientName' => $names[$booking->person_id] ?? null,
                'phone' => $contact === null ? null : ($whole ? $contact['phone'] : BdPhone::mask($contact['phone'])),
                'phoneOf' => $whole ? $contact['of']->value : null,
                'phoneName' => $whole ? $contact['name'] : null,
                'bookedBy' => $bookedBy[$booking->id],
                'doctorName' => ($doctor['name'] ?? null) === null ? null : trim($doctor['title'].' '.$doctor['name']),
                'startsAt' => $booking->scheduled_start?->toIso8601ZuluString(),
                'mode' => $booking->mode,
                'status' => $booking->status,
                'feeTaka' => $booking->fee_taka,
                'doctorCannotCome' => $isOut,
                'standsAgain' => $standsAgain,
                'planChanged' => $toCome && ! $isOut && isset($changed[$booking->slot_id]),
                'doctorLocked' => $toCome && isset($locked[$booking->doctor_id]) && $booking->scheduled_start?->lessThanOrEqualTo($soon) === true,
                'calledAt' => $booking->doctor_out_called_at?->toIso8601ZuluString(),
                'calledByName' => $callers[$booking->doctor_out_called_by] ?? null,
                'calledUrl' => $callIsDue ? "/admin/bookings/{$booking->id}/called" : null,
                'url' => "/admin/bookings/{$booking->id}",
            ];
        }
        $this->logReads($found);

        return $rows;
    }

    /**
     * One line a person, all of them in one insert.
     *
     * @param  array<string, string>  $found  person by booking id
     */
    private function logReads(array $found): void
    {
        $reads = [];
        foreach (array_unique($found) as $bookingId => $personId) {
            $reads[] = ['person' => $personId, 'subject' => (new Booking)->forceFill(['id' => $bookingId])];
        }
        $this->access->logMany($reads, AccessBasis::StaffPermission);
    }
}
