<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers;

use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Support\Actions\Reviews\GiveFeedback;
use App\Modules\Support\Http\Requests\WriteToSupportRequest;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/** The doctor's own words about a consult they gave, for operations and the medical lead (DA-50, plan-WP-15 decision 37). */
final class DoctorNoteController
{
    public function __invoke(WriteToSupportRequest $request, string $consult, #[CurrentUser] User $doctor, GiveFeedback $give): RedirectResponse
    {
        $give->handle($doctor, strtolower($consult), $request->body());
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('reviews.toast.note_sent')]);

        return redirect()->back(303);
    }
}
