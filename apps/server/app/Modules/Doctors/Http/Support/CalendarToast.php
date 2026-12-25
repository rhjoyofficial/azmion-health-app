<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support;

use App\Core\Ui\Words;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/** Back to the page with the words of a change that was saved, and how many consults stand outside the hours now, if any do. */
final class CalendarToast
{
    public static function back(string $words, int $kept): RedirectResponse
    {
        $message = Words::get($words);
        Inertia::flash('toast', $kept === 0
            ? ['type' => 'success', 'message' => $message]
            : ['type' => 'warning', 'message' => $message.' '.Words::get('schedule.toast.kept.'.($kept === 1 ? 'one' : 'other'), ['count' => $kept])]);

        return back(303);
    }
}
