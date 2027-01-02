<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Modules\DoctorPortal\Support\Intervention;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/** Where a doctor or the office stands after "cannot come": back at their list, or at the page that waits for the patient. */
final class DoctorOutAnswer
{
    /** @param  'console'|'admin'  $surface */
    public static function after(Intervention $done, string $surface): RedirectResponse
    {
        $isAsked = $done->decision === Intervention::PENDING;
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('booking_doctor_out.toast.'.($isAsked ? 'asked' : $done->action))]);

        return redirect()->to(PublicUrl::to(match (true) {
            $isAsked => "/{$surface}/bookings/{$done->bookingId}/pass-doctors",
            // The booking may be a colleague's by now, so the doctor goes back to the list.
            $surface === 'console' => '/console/bookings',
            default => "/admin/bookings/{$done->bookingId}",
        }), 303);
    }
}
