<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Admin;

use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Actions\Office\ListOfficeBookings;
use App\Modules\Booking\Actions\Office\NoteCall;
use App\Modules\Booking\Actions\Office\ShowOfficeBooking;
use App\Modules\Booking\Http\Requests\OfficeCancelRequest;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingProblem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * WP-12a group D, the office: the list, one booking of it, cancel, and "called" (decisions 31 and 46). The role is asked before the
 * booking is looked for, so who may not look learns from no answer which ids exist.
 */
final class OfficeBookingController
{
    public function index(Request $request, ListOfficeBookings $list): Response
    {
        Gate::authorize('readOffice', Booking::class);

        return Inertia::render('admin/bookings/index', ['bookings' => $list->handle(self::staff($request), $request)]);
    }

    public function show(Request $request, string $booking, ShowOfficeBooking $show): Response
    {
        Gate::authorize('readOffice', Booking::class);

        return Inertia::render('admin/bookings/show', $show->handle(self::staff($request), strtolower($booking)));
    }

    public function cancel(OfficeCancelRequest $request, string $booking): RedirectResponse
    {
        $id = self::changeable($booking);
        // Asked from the container, not as a parameter: until group B's class stands here, a test puts a stand-in.
        try {
            app(CancelBooking::class)->handle($id, $request->by(self::staff($request)));
        } catch (BookingProblem $problem) {
            // The words of this code speak to the patient ("you get back"); the office reads about the patient.
            throw $problem->problem !== 'share_changed' ? $problem : new BookingProblem($problem->problem, $problem->status, $problem->field,
                $problem->facts, Words::get('booking_office.share_changed'));
        }

        return self::back($id, 'cancelled');
    }

    public function called(Request $request, string $booking, NoteCall $note): RedirectResponse
    {
        $id = self::changeable($booking);
        $note->handle(self::staff($request), $id);

        return self::back($id, 'called');
    }

    /** The id of a booking this login may change, or 403 for the login and 404 for the id, in this order. */
    private static function changeable(string $booking): string
    {
        Gate::authorize('changeAsOffice', new Booking);
        $id = strtolower($booking);

        return Booking::query()->whereKey($id)->exists() ? $id : throw new NotFoundHttpException;
    }

    private static function staff(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }

    private static function back(string $id, string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get("booking_office.toast.{$toast}")]);

        return redirect()->back(303, [], PublicUrl::to("/admin/bookings/{$id}"));
    }
}
