<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Web;

use App\Core\Http\StaleWrite;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Actions\Intake\SaveIntake;
use App\Modules\Booking\Http\Requests\IntakeRequest;
use App\Modules\Booking\Support\BookingProblem;
use Illuminate\Http\RedirectResponse;

/** WP-12a group C: the form before the consult (decision 27). */
final class IntakeController
{
    public function update(IntakeRequest $request, string $person, string $booking, SaveIntake $save): RedirectResponse
    {
        $personId = BindPerson::person($request)->id;
        try {
            $save->handle(AccountPages::user($request), $personId, $booking, $request->answers(), $request->version());
        } catch (StaleWrite) {
            // Its own answer would visit the page again and throw away what was typed here. This one goes back to the form.
            throw new BookingProblem('stale_write');
        }

        return redirect()->route('app.people.bookings.show', ['person' => $personId, 'booking' => $booking], 303);
    }
}
