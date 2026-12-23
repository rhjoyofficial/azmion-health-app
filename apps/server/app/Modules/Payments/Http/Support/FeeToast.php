<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Support;

use App\Core\Ui\Words;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/** Back to the page a write came from, with one line that says what was done. */
final class FeeToast
{
    public static function back(string $words): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get($words)]);

        return back(303);
    }

    /** @param  'accept'|'counter'|'decline'|string  $answer */
    public static function answered(string $answer): RedirectResponse
    {
        return self::back(match ($answer) {
            'accept' => 'fees.toast.offer_accepted',
            'counter' => 'fees.toast.offer_sent',
            default => 'fees.toast.offer_declined',
        });
    }
}
