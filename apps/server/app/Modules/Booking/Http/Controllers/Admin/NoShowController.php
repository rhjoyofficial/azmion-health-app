<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Admin;

use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Booking\Actions\NoShow\OverrideNoShow;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** WP-12b group H: the office puts a no-show right. The share is typed, never taken from the rule, so the page says it in taka first. */
final class NoShowController
{
    public function __invoke(Request $request, string $booking, OverrideNoShow $override): RedirectResponse
    {
        $input = $request->validate([
            'party' => ['bail', 'required', 'string', Rule::in(['doctor', 'patient'])],
            'refund_bp' => ['bail', 'required', 'integer', 'min:0', 'max:10000'],
            'reason' => ['bail', 'required', 'string', 'min:10', 'max:500'],
        ]);
        $user = $request->user();
        $override->handle($user instanceof User ? $user : abort(401), strtolower($booking), $input['party'], (int) $input['refund_bp'], $input['reason']);

        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('booking_office.toast.no_show')]);

        return redirect()->back(303, [], PublicUrl::to('/admin/bookings/'.strtolower($booking)));
    }
}
