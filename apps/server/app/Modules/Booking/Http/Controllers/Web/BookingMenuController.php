<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Web;

use App\Models\User;
use App\Modules\Booking\Http\Support\ChosenPerson;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The two entries of the patient menu. A menu names no person, so they send on to the chosen one. */
final readonly class BookingMenuController
{
    public function __construct(private ChosenPerson $chosen) {}

    public function bookings(Request $request): RedirectResponse
    {
        return $this->to($request, 'bookings');
    }

    public function book(Request $request): RedirectResponse
    {
        return $this->to($request, 'book');
    }

    private function to(Request $request, string $page): RedirectResponse
    {
        /** @var User $viewer the route asks for a sign-in */
        $viewer = $request->user();

        return redirect()->to("/app/people/{$this->chosen->idFor($request, $viewer)}/{$page}");
    }
}
