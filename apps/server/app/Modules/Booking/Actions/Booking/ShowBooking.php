<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Booking;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Audit\AuditContext;
use App\Models\User;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Policies\BookingPolicy;
use App\Modules\Booking\Support\BookingAccess;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Opens one booking: for the patient's side and a reader, or for its doctor (plan-WP-12 decision 6). Whoever opens it for somebody
 * else leaves a line in the access log. Every no is the 404 of an id that does not exist.
 */
final class ShowBooking
{
    public function __construct(private readonly BookingAccess $access, private readonly BookingPolicy $policy, private readonly AccessLogger $accessLog, private readonly AuditContext $audit) {}

    /** @param  string|null  $personId  the person in the address; null in the app, which names the booking alone */
    public function handle(User $viewer, string $bookingId, ?string $personId = null): Booking
    {
        $booking = $personId === null ? $this->access->openAsReader($viewer, $bookingId) : $this->access->find($viewer, $personId, $bookingId);
        $basis = $this->access->reader($viewer, $booking->person_id);
        if ($basis !== PersonBasis::Own) {
            $this->accessLog->log($booking->person_id, $booking, PersonAccess::accessBasis($basis));
        }

        return $booking;
    }

    public function asDoctor(User $doctor, string $bookingId): Booking
    {
        $booking = Str::isUuid($bookingId) ? Booking::query()->find($bookingId) : null;
        if ($booking === null || $this->policy->readAsDoctor($doctor, $booking)->denied()) {
            throw new NotFoundHttpException;
        }
        // The website takes the role from the session. The app has none, and its door lets only the app of a doctor through.
        $this->audit->setActorRole('DOC');
        $this->accessLog->log($booking->person_id, $booking, AccessBasis::Consult);

        return $booking;
    }
}
