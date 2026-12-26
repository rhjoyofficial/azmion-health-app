<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Web;

use App\Models\User;
use App\Modules\Booking\Http\Support\ChosenPerson;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The two entries of the patient menu. A menu names no person, so they send on to the chosen one. */
final class BookingMenuController
{
    public function bookings(Request $request, ChosenPerson $chosen): RedirectResponse
    {
        return $this->to($request, $chosen, 'bookings');
    }

    public function book(Request $request, ChosenPerson $chosen): RedirectResponse
    {
        return $this->to($request, $chosen, 'book');
    }

    private function to(Request $request, ChosenPerson $chosen, string $page): RedirectResponse
    {
        /** @var User $viewer the route asks for a sign-in */
        $viewer = $request->user();

        return redirect()->to("/app/people/{$chosen->idFor($request, $viewer)}/{$page}");
    }
}
